<?php

declare(strict_types=1);

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\Logo;
use App\Domains\Platform\Services\PlatformSettings;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Storage::fake('public');
    $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create();
});

it('shares no logo until one is uploaded', function () {
    $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->where('logoUrl', null));
});

it('stores an uploaded logo and shares it on auth and app pages', function () {
    $this->actingAs($this->admin)
        ->post('/admin/settings/logo', ['logo' => UploadedFile::fake()->image('logo.png', 128, 128)])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $path = app(PlatformSettings::class)->get(PlatformSettingKey::Logo);
    Storage::disk('public')->assertExists($path);
    $url = app(Logo::class)->url();
    expect($url)->toStartWith('/storage/branding/logo-');

    $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('logoUrl', $url));
    $this->actingAs($this->admin)->get('/admin/settings')->assertInertia(fn (AssertableInertia $page) => $page->where('general.logo_url', $url));

    auth()->logout();
    $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->where('logoUrl', $url));
});

it('replaces and resets the logo, deleting the old file', function () {
    $this->actingAs($this->admin)->post('/admin/settings/logo', ['logo' => UploadedFile::fake()->image('a.png')]);
    $first = app(Logo::class)->path();

    $this->actingAs($this->admin)->post('/admin/settings/logo', ['logo' => UploadedFile::fake()->image('b.png')]);
    $second = app(Logo::class)->path();
    Storage::disk('public')->assertMissing($first);

    $this->actingAs($this->admin)->delete('/admin/settings/logo')->assertRedirect();
    Storage::disk('public')->assertMissing($second);
    expect(app(Logo::class)->url())->toBeNull();
});

it('refuses unsafe svgs and other file types', function () {
    $this->actingAs($this->admin)
        ->post('/admin/settings/logo', ['logo' => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])
        ->assertSessionHasErrors('logo');

    $this->actingAs($this->admin)
        ->post('/admin/settings/logo', ['logo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
        ->assertSessionHasErrors('logo');

    expect(app(Logo::class)->path())->toBeNull();
});

it('is only for super admins', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)
        ->post('/admin/settings/logo', ['logo' => UploadedFile::fake()->image('logo.png')])
        ->assertForbidden();
});
