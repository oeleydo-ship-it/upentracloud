<?php

declare(strict_types=1);

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia;

it('shows catalog summary and defaults on the admin providers page', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->get('/admin/providers')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/providers')
        ->has('catalog')
        ->where('defaults', ['provider' => null, 'region' => null])
        ->where('managedEnabled', true));
});

it('allows super admin to save default managed provider and region', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($user)->put('/admin/providers/defaults', [
        'default_provider' => ProviderType::Fake->value,
        'default_region' => 'fake-1',
    ])->assertForbidden();

    $this->actingAs($admin)->put('/admin/providers/defaults', [
        'default_provider' => ProviderType::Fake->value,
        'default_region' => 'fake-1',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $settings = app(PlatformSettings::class);
    expect($settings->get(PlatformSettingKey::DefaultManagedProvider))->toBe(ProviderType::Fake->value)
        ->and($settings->get(PlatformSettingKey::DefaultManagedRegion))->toBe('fake-1');
});

it('dispatches catalog sync jobs from admin providers sync', function () {
    Bus::fake();
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->post('/admin/providers/sync')->assertRedirect();

    Bus::assertDispatched(SyncProviderCatalog::class);
});
