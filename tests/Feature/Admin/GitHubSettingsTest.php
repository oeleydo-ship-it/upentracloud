<?php

declare(strict_types=1);

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\SourceControl\Services\GitHubOAuth;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Inertia\Testing\AssertableInertia;

function gitHubSettingsPayload(array $overrides = []): array
{
    return [
        'client_id' => 'Ov23liAdmin',
        'client_secret' => 'super-secret-github-value',
        'sign_in_enabled' => true,
        'repositories_enabled' => true,
        ...$overrides,
    ];
}

it('only lets super admins change the GitHub settings', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->put('/admin/settings/github', gitHubSettingsPayload())->assertForbidden();

    expect(app(GitHubOAuth::class)->isConfigured())->toBeFalse();
});

it('stores the client secret encrypted and never sends it to the browser', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->put('/admin/settings/github', gitHubSettingsPayload())->assertRedirect();

    $settings = app(PlatformSettings::class);
    $raw = $settings->get(PlatformSettingKey::GitHubOAuthClientSecret);
    expect($raw)->not->toBe('super-secret-github-value')
        ->and(Crypt::decryptString($raw))->toBe('super-secret-github-value')
        ->and($settings->get(PlatformSettingKey::GitHubOAuthClientId))->toBe('Ov23liAdmin')
        ->and(app(GitHubOAuth::class)->signInEnabled())->toBeTrue()
        ->and(app(GitHubOAuth::class)->repositoriesEnabled())->toBeTrue();

    $this->actingAs($admin)->get('/admin/settings?tab=github')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('github.client_id', 'Ov23liAdmin')
            ->where('github.has_client_secret', true)
            ->where('github.client_secret_preview', 'supe••••alue')
            ->where('github.configured', true)
            ->where('github.callback_url', url('/auth/github/callback')))
        ->assertDontSee('super-secret-github-value');
});

it('keeps the saved secret when the field is left blank, and removes it on request', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    $this->actingAs($admin)->put('/admin/settings/github', gitHubSettingsPayload());

    $this->actingAs($admin)->put('/admin/settings/github', gitHubSettingsPayload(['client_secret' => '']));
    expect(app(GitHubOAuth::class)->clientSecret())->toBe('super-secret-github-value');

    $this->actingAs($admin)->put('/admin/settings/github', gitHubSettingsPayload(['client_secret' => '', 'clear_client_secret' => true]));
    expect(app(GitHubOAuth::class)->clientSecret())->toBeNull()
        ->and(app(GitHubOAuth::class)->isConfigured())->toBeFalse();
});

it('falls back to .env and lets saved values override it', function () {
    config(['services.github.client_id' => 'env-id', 'services.github.client_secret' => 'env-secret']);
    $github = app(GitHubOAuth::class);

    expect($github->clientId())->toBe('env-id')
        ->and($github->isConfigured())->toBeTrue()
        ->and($github->repositoriesEnabled())->toBeTrue()
        ->and($github->signInEnabled())->toBeFalse(); // sign-in is opt-in

    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    $this->actingAs($admin)->put('/admin/settings/github', gitHubSettingsPayload());

    expect($github->clientId())->toBe('Ov23liAdmin')
        ->and($github->clientSecret())->toBe('super-secret-github-value');
});

it('turns off connecting repositories', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    $this->actingAs($admin)->put('/admin/settings/github', gitHubSettingsPayload(['repositories_enabled' => false]));

    $this->actingAs($admin)->get('/auth/github')->assertRedirect();
    expect(session()->has('github.oauth_intent'))->toBeFalse();

    $this->actingAs($admin)->get('/apps/create')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('githubAvailable', false));
});
