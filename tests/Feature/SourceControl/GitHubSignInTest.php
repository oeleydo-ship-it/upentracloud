<?php

declare(strict_types=1);

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\SourceControl\Models\SourceControlAccount;
use App\Http\Controllers\SourceControl\GitHubOAuthController;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Inertia\Testing\AssertableInertia;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as GitHubUser;

function enableGitHubSignIn(bool $signIn = true, bool $repositories = true): void
{
    $admin = User::factory()->superAdmin()->create();
    $settings = app(PlatformSettings::class);
    $settings->set(PlatformSettingKey::GitHubOAuthClientId, 'Ov23liSaved', $admin);
    $settings->set(PlatformSettingKey::GitHubOAuthClientSecret, Crypt::encryptString('saved-github-secret'), $admin);
    $settings->set(PlatformSettingKey::GitHubSignInEnabled, $signIn, $admin);
    $settings->set(PlatformSettingKey::GitHubRepositoriesEnabled, $repositories, $admin);
}

/** @param array<string, mixed> $attributes */
function fakeGitHubUser(array $attributes = []): GitHubUser
{
    $user = (new GitHubUser)->setToken('gho_login')->setApprovedScopes(['read:user', 'user:email'])
        ->map([...['id' => 777, 'nickname' => 'octo', 'name' => 'Octo Cat', 'email' => 'octo@example.com'], ...$attributes]);
    Socialite::shouldReceive('driver->user')->andReturn($user);

    return $user;
}

function gitHubLoginCallback(mixed $test): mixed
{
    return $test->withSession([GitHubOAuthController::INTENT => 'login'])->get('/auth/github/callback?code=x&state=y');
}

it('hides the GitHub button until it is configured and turned on', function () {
    $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->where('githubSignIn', false));
    $this->get('/register')->assertInertia(fn (AssertableInertia $page) => $page->where('githubSignIn', false));

    enableGitHubSignIn();

    $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->where('githubSignIn', true));
    $this->get('/register')->assertInertia(fn (AssertableInertia $page) => $page->where('githubSignIn', true));
});

it('refuses to start GitHub sign-in when it is turned off', function () {
    enableGitHubSignIn(signIn: false);

    $this->get('/auth/github/login')->assertRedirect('/login')->assertSessionHasErrors('email');
});

it('sends guests to GitHub with only profile and email scopes, using the saved client ID', function () {
    enableGitHubSignIn();

    $response = $this->get('/auth/github/login');

    $location = (string) $response->headers->get('Location');
    expect($location)->toStartWith('https://github.com/login/oauth/authorize')
        ->toContain('client_id=Ov23liSaved')
        ->toContain('scope=read%3Auser%2Cuser%3Aemail')
        ->toContain('redirect_uri='.urlencode(url('/auth/github/callback')))
        ->not->toContain('repo');
    $response->assertSessionHas(GitHubOAuthController::INTENT, 'login');
});

it('signs up a new user with a verified email and a personal team', function () {
    enableGitHubSignIn();
    fakeGitHubUser();

    gitHubLoginCallback($this)->assertRedirect('/dashboard');

    $user = User::query()->where('email', 'octo@example.com')->sole();
    $this->assertAuthenticatedAs($user);
    expect($user->name)->toBe('Octo Cat')
        ->and($user->github_id)->toBe('777')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->current_team_id)->not->toBeNull()
        // A sign-in is not a repository connection: that needs repo scopes.
        ->and(SourceControlAccount::query()->exists())->toBeFalse();
});

it('links an existing account by its verified email', function () {
    enableGitHubSignIn();
    $existing = User::factory()->withPersonalTeam()->unverified()->create(['email' => 'octo@example.com']);
    fakeGitHubUser();

    gitHubLoginCallback($this)->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($existing);
    $existing->refresh();
    expect($existing->github_id)->toBe('777')
        ->and($existing->email_verified_at)->not->toBeNull()
        ->and(User::query()->count())->toBe(2); // the existing user plus the admin
});

it('signs in by GitHub account even after the GitHub email changed', function () {
    enableGitHubSignIn();
    $existing = User::factory()->withPersonalTeam()->create(['email' => 'old@example.com']);
    $existing->forceFill(['github_id' => '777'])->save();
    fakeGitHubUser(['email' => 'new@example.com']);

    gitHubLoginCallback($this)->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($existing);
});

it('refuses a GitHub account without a verified email', function () {
    enableGitHubSignIn();
    fakeGitHubUser(['email' => null]);

    gitHubLoginCallback($this)->assertRedirect('/login')->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('sends two-factor users to the challenge instead of signing them in', function () {
    enableGitHubSignIn();
    $user = User::factory()->withPersonalTeam()->withTwoFactor()->create(['email' => 'octo@example.com']);
    fakeGitHubUser();

    gitHubLoginCallback($this)->assertRedirect(route('two-factor.login'))->assertSessionHas('login.id', $user->id);

    $this->assertGuest();
});

it('refuses suspended users', function () {
    enableGitHubSignIn();
    User::factory()->withPersonalTeam()->create(['email' => 'octo@example.com', 'suspended_at' => now()]);
    fakeGitHubUser();

    gitHubLoginCallback($this)->assertRedirect('/login')->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('returns to login with a message when GitHub does not confirm the sign-in', function () {
    enableGitHubSignIn();
    Socialite::shouldReceive('driver->user')->andThrow(new InvalidStateException);

    gitHubLoginCallback($this)->assertRedirect('/login')->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('sends a guest without a sign-in in progress to login', function () {
    enableGitHubSignIn();

    $this->get('/auth/github/callback?code=x&state=y')->assertRedirect('/login');
});
