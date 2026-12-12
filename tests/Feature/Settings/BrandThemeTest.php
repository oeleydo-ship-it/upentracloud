<?php

declare(strict_types=1);

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\BrandTheme;
use App\Domains\Platform\Services\PlatformSettings;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->user = User::factory()->withPersonalTeam()->create();
    $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create();
});

it('uses Teal with no stylesheet until anyone picks colours', function () {
    $this->actingAs($this->user)->get('/settings/appearance')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/appearance')
            ->where('theme', null)
            ->where('platformTheme.preset', 'teal')
            ->has('presets', count(BrandTheme::PRESETS))
            ->where('brandTheme.preset', 'teal')
            ->where('brandTheme.css', ''));
});

it('saves a preset for the user and prints it in the page head', function () {
    $this->actingAs($this->user)
        ->put('/settings/appearance/theme', ['preset' => 'navy'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($this->user->fresh()->brand_theme)->toBe(['preset' => 'navy']);

    $this->actingAs($this->user)->get('/settings/appearance')
        ->assertSee('--sidebar:#081b4b;', false)
        ->assertSee('--primary:#0069ff;', false)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('theme.preset', 'navy')
            ->where('brandTheme.sidebar', '#081b4b')
            ->where('brandTheme.css', fn (string $css) => str_starts_with($css, 'html:root{')));
});

it('saves custom colours, lower-cased, and drops colours sent with a preset', function () {
    $this->actingAs($this->user)
        ->put('/settings/appearance/theme', ['preset' => 'custom', 'sidebar' => '#1A2B3C', 'primary' => '#FFCC00'])
        ->assertSessionHasNoErrors();

    expect($this->user->fresh()->brand_theme)->toEqual(['preset' => 'custom', 'sidebar' => '#1a2b3c', 'primary' => '#ffcc00']);

    $this->actingAs($this->user)
        ->put('/settings/appearance/theme', ['preset' => 'plum', 'sidebar' => '#000000', 'primary' => '#000000'])
        ->assertSessionHasNoErrors();

    expect($this->user->fresh()->brand_theme)->toBe(['preset' => 'plum']);
});

it('rejects bad colours and unknown presets', function (array $payload, array $errors) {
    $this->actingAs($this->user)
        ->put('/settings/appearance/theme', $payload)
        ->assertSessionHasErrors($errors);

    expect($this->user->fresh()->brand_theme)->toBeNull();
})->with([
    'unknown preset' => [['preset' => 'neon'], ['preset']],
    'no preset' => [[], ['preset']],
    'custom without colours' => [['preset' => 'custom'], ['sidebar', 'primary']],
    'short hex' => [['preset' => 'custom', 'sidebar' => '#fff', 'primary' => '#056555'], ['sidebar']],
    'no hash' => [['preset' => 'custom', 'sidebar' => '103532', 'primary' => '#056555'], ['sidebar']],
    'css injection' => [['preset' => 'custom', 'sidebar' => '#103532', 'primary' => 'red;}body{display:none'], ['primary']],
    'named colour' => [['preset' => 'custom', 'sidebar' => '#103532', 'primary' => 'teal'], ['primary']],
]);

it('resets the user back to the platform default', function () {
    $this->user->forceFill(['brand_theme' => ['preset' => 'rose']])->save();

    $this->actingAs($this->user)
        ->delete('/settings/appearance/theme')
        ->assertRedirect();

    expect($this->user->fresh()->brand_theme)->toBeNull();
});

it('needs a signed-in user', function () {
    $this->put('/settings/appearance/theme', ['preset' => 'navy'])->assertRedirect('/login');
});

it('lets a super admin set the platform default, which users without their own colours get', function () {
    $this->actingAs($this->admin)
        ->put('/admin/settings/theme', ['preset' => 'custom', 'sidebar' => '#222222', 'primary' => '#AA3366'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(app(PlatformSettings::class)->get(PlatformSettingKey::BrandTheme))
        ->toEqual(['preset' => 'custom', 'sidebar' => '#222222', 'primary' => '#aa3366']);

    $this->actingAs($this->user)->get('/settings/appearance')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('theme', null)
            ->where('platformTheme.primary', '#aa3366')
            ->where('brandTheme.primary', '#aa3366'));

    // A user's own choice wins over the platform default.
    $this->user->forceFill(['brand_theme' => ['preset' => 'teal']])->save();

    $this->actingAs($this->user)->get('/settings/appearance')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('brandTheme.preset', 'teal')
            ->where('brandTheme.css', ''));

    $this->actingAs($this->admin)->get('/admin/settings')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('general.theme.primary', '#aa3366')
            ->where('general.default_theme.preset', 'teal')
            ->has('general.theme_presets'));
});

it('validates and resets the platform default', function () {
    $this->actingAs($this->admin)
        ->put('/admin/settings/theme', ['preset' => 'custom', 'sidebar' => 'url(x)', 'primary' => '#056555'])
        ->assertSessionHasErrors('sidebar');

    $this->actingAs($this->admin)->put('/admin/settings/theme', ['preset' => 'graphite'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->delete('/admin/settings/theme')->assertRedirect();

    expect(app(BrandTheme::class)->platform()['preset'])->toBe('teal');
});

it('keeps the platform default to super admins', function () {
    $this->actingAs($this->user)->put('/admin/settings/theme', ['preset' => 'navy'])->assertForbidden();
    $this->actingAs($this->user)->delete('/admin/settings/theme')->assertForbidden();

    expect(app(PlatformSettings::class)->get(PlatformSettingKey::BrandTheme))->toBeNull();
});

it('ignores a stored theme that is not valid', function () {
    $this->user->forceFill(['brand_theme' => ['preset' => 'custom', 'sidebar' => 'red', 'primary' => '#000000']])->save();

    expect(app(BrandTheme::class)->effective($this->user)['preset'])->toBe('teal');
});

it('derives readable foregrounds and AA dark-mode primaries', function () {
    expect(BrandTheme::readableOn('#103532'))->toBe('#ffffff')
        ->and(BrandTheme::readableOn('#70ebcb'))->not->toBe('#ffffff');

    foreach (BrandTheme::PRESETS as $preset) {
        $light = BrandTheme::lightVars($preset['sidebar'], $preset['primary']);
        $dark = BrandTheme::darkVars($preset['sidebar'], $preset['primary']);

        expect(BrandTheme::contrast($light['--sidebar-foreground'], $light['--sidebar']))->toBeGreaterThanOrEqual(4.5)
            ->and(BrandTheme::contrast($light['--primary-foreground'], $light['--primary']))->toBeGreaterThanOrEqual(4.5)
            ->and(BrandTheme::contrast($dark['--primary'], '#18201f'))->toBeGreaterThanOrEqual(4.5)
            ->and(BrandTheme::contrast($dark['--primary-foreground'], $dark['--primary']))->toBeGreaterThanOrEqual(4.5);
    }

    // A pale custom sidebar gets dark text, and a dark sidebar with light text in dark mode.
    expect(BrandTheme::lightVars('#f2f2f2', '#056555')['--sidebar-accent-foreground'])->not->toBe('#ffffff')
        ->and(BrandTheme::luminance(BrandTheme::darkVars('#e6ecef', '#c2410c')['--sidebar']))->toBeLessThanOrEqual(0.015)
        ->and(BrandTheme::darkVars('#e6ecef', '#c2410c')['--sidebar-accent-foreground'])->toBe('#ffffff');
});
