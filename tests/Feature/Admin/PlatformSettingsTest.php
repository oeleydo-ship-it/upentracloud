<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;

it('blocks non super admins from the admin area', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->get('/admin/settings')->assertForbidden();
    $this->actingAs($user)->put('/admin/settings', ['managed' => false, 'own_provider' => true, 'byo' => true])
        ->assertForbidden();

    expect(app(PlatformSettings::class)->get(PlatformSettingKey::ManagedServersEnabled))->toBeTrue();
});

it('redirects guests to login', function () {
    $this->get('/admin/settings')->assertRedirect('/login');
});

it('defaults every server mode to enabled', function () {
    $settings = app(PlatformSettings::class);

    expect($settings->get(PlatformSettingKey::ManagedServersEnabled))->toBeTrue()
        ->and($settings->get(PlatformSettingKey::OwnProviderServersEnabled))->toBeTrue()
        ->and($settings->get(PlatformSettingKey::ByoServersEnabled))->toBeTrue()
        ->and($settings->serverModes())->toBe(['managed' => true, 'ownProvider' => true, 'byo' => true]);
});

it('applies a switch on the next request even when the old value was cached', function () {
    config(['cache.default' => 'array']);
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    app(PlatformSettings::class)->get(PlatformSettingKey::ByoServersEnabled); // warm the cache

    $this->actingAs($admin)
        ->put('/admin/settings', ['managed' => true, 'own_provider' => true, 'byo' => false])
        ->assertRedirect();

    $this->actingAs($admin)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('serverModes.byo', false)
        ->where('serverModes.managed', true));
    expect(Cache::get('platform_settings:servers.byo.enabled'))->not->toBeTrue();
});

it('validates the switches as booleans', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->put('/admin/settings', ['managed' => 'maybe', 'own_provider' => true, 'byo' => true])
        ->assertSessionHasErrors('managed');
});

it('audits setting changes with before and after', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->put('/admin/settings', ['managed' => false, 'own_provider' => true, 'byo' => true]);

    $log = AuditLog::query()->where('action', 'platform.setting_changed')->sole();
    expect($log->changes)->toEqual(['servers.managed.enabled' => [true, false]])
        ->and($log->user_id)->toBe($admin->id);
});

it('makes a user a super admin from the command line', function () {
    $user = User::factory()->create(['email' => 'boss@example.com']);

    $this->artisan('upentra:make-super-admin', ['email' => 'boss@example.com'])
        ->expectsOutputToContain('boss@example.com is now a super admin.')
        ->assertSuccessful();

    expect($user->fresh()->is_super_admin)->toBeTrue();
});

it('fails clearly for an unknown email', function () {
    $this->artisan('upentra:make-super-admin', ['email' => 'ghost@example.com'])
        ->expectsOutputToContain('No user with email ghost@example.com.')
        ->assertFailed();
});

it('writes the new value through to the cache so a racing reader cannot re-cache the old one', function () {
    config(['cache.default' => 'array']);
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    app(PlatformSettings::class)->set(PlatformSettingKey::ByoServersEnabled, false, $admin);

    expect(Cache::get(PlatformSettings::cacheKey(PlatformSettingKey::ByoServersEnabled)))->toBe(['value' => false]);
});

it('exposes managed server readiness on the admin settings page', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->get('/admin/settings')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/settings')
        ->has('managedReadiness', fn (AssertableInertia $readiness) => $readiness
            ->where('providerAccounts', 0)
            ->where('hasGlobalMarkup', false)
            ->where('catalogSizes', 0)));
});
