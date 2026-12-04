<?php

declare(strict_types=1);

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Models\PlatformSetting;
use App\Domains\Platform\Services\PlatformSettings;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    config(['install.assume_installed' => false]);
    Storage::fake('local');
});

function installPayload(array $overrides = []): array
{
    return [
        'app_name' => 'Acme Cloud',
        'name' => 'Ada Admin',
        'email' => 'ada@example.com',
        'password' => 'correct-horse-battery-1',
        'password_confirmation' => 'correct-horse-battery-1',
        ...$overrides,
    ];
}

it('sends every page to the installer on a fresh install', function (string $path): void {
    $this->get($path)->assertRedirect('/install');
})->with(['/', '/login', '/register', '/dashboard', '/admin/settings']);

it('uses an Inertia location response for Inertia visits', function (): void {
    $this->get('/dashboard', ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', url('/install'));
});

it('leaves the health check alone', function (): void {
    $this->get('/up')->assertOk();
});

it('shows the setup wizard', function (): void {
    $this->get('/install')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('install/index')
            ->has('defaultAppName')
            ->has('passwordRules'));
});

it('creates the super admin, saves the app name and signs in', function (): void {
    $this->post('/install', installPayload())->assertRedirect(route('dashboard'));

    $user = User::query()->where('email', 'ada@example.com')->firstOrFail();

    expect($user->is_super_admin)->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->name)->toBe('Ada Admin')
        ->and($user->teams()->count())->toBe(1)
        ->and(app(PlatformSettings::class)->get(PlatformSettingKey::AppName))->toBe('Acme Cloud')
        ->and(PlatformSetting::query()->find(PlatformSettingKey::InstallCompletedAt->value))->not->toBeNull()
        ->and(config('app.name'))->toBe('Acme Cloud');

    $this->assertAuthenticatedAs($user);
    Storage::disk('local')->assertExists('installed.json');
});

it('locks the installer for good once installed', function (): void {
    $this->post('/install', installPayload())->assertRedirect();

    $this->get('/install')->assertNotFound();
    $this->post('/install', installPayload(['email' => 'mallory@example.com']))->assertNotFound();

    expect(User::query()->where('is_super_admin', true)->count())->toBe(1);
});

it('stays locked after the marker file is lost', function (): void {
    $this->post('/install', installPayload())->assertRedirect();
    Storage::disk('local')->delete('installed.json');
    app()->forgetScopedInstances();

    $this->get('/install')->assertNotFound();
});

it('treats an existing install with a super admin as installed', function (): void {
    User::factory()->create(['is_super_admin' => true]);

    $this->get('/install')->assertNotFound();
    $this->get('/login')->assertOk();
});

it('validates the form', function (array $overrides, string $field): void {
    $this->post('/install', installPayload($overrides))->assertSessionHasErrors($field);

    expect(User::query()->count())->toBe(0);
})->with([
    'missing app name' => [['app_name' => ''], 'app_name'],
    'long app name' => [['app_name' => str_repeat('a', 61)], 'app_name'],
    'bad email' => [['email' => 'not-an-email'], 'email'],
    'unconfirmed password' => [['password_confirmation' => 'something-else-1'], 'password'],
]);

it('lets a super admin rename the app later', function (): void {
    config(['install.assume_installed' => true]);
    $admin = User::factory()->withTwoFactor()->create(['is_super_admin' => true]);

    $this->actingAs($admin)->put('/admin/settings/general', ['app_name' => 'Renamed Cloud'])->assertRedirect();

    expect(app(PlatformSettings::class)->get(PlatformSettingKey::AppName))->toBe('Renamed Cloud');
});

it('does not let other users rename the app', function (): void {
    config(['install.assume_installed' => true]);

    $this->actingAs(User::factory()->create())->put('/admin/settings/general', ['app_name' => 'Nope'])->assertForbidden();
});
