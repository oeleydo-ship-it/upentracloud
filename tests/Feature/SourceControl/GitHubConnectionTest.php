<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Audit\Models\SecurityEvent;
use App\Domains\Servers\Models\Server;
use App\Domains\SourceControl\Models\SourceControlAccount;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as GitHubUser;

function connectGitHub(User $user): SourceControlAccount
{
    return SourceControlAccount::query()->create([
        'user_id' => $user->id, 'provider' => 'github', 'provider_user_id' => '42',
        'username' => 'octo', 'token' => 'gho_secret', 'scopes' => 'repo,admin:repo_hook',
    ]);
}

beforeEach(function () {
    config(['services.github.client_id' => 'env-client-id', 'services.github.client_secret' => 'env-client-secret']);
});

it('explains that GitHub is not set up instead of sending users to a broken GitHub page', function () {
    config(['services.github.client_id' => null, 'services.github.client_secret' => null]);
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->from('/apps/create')->get('/auth/github')->assertRedirect('/apps/create');
    $this->actingAs($user)->get('/apps/create')->assertInertia(fn ($page) => $page->where('githubAvailable', false));
});

it('returns to the New app page after connecting and links the GitHub account for sign-in', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $redirect = $this->actingAs($user)->get('/auth/github?next=/apps/create');
    expect($redirect->headers->get('Location'))->toContain('client_id=env-client-id')
        ->toContain('redirect_uri='.urlencode(url('/auth/github/callback')));

    $gitHubUser = (new GitHubUser)->setToken('gho_secret')->setApprovedScopes(['repo', 'admin:repo_hook'])
        ->map(['id' => 42, 'nickname' => 'octo']);
    Socialite::shouldReceive('driver->user')->andReturn($gitHubUser);

    $this->actingAs($user)->get('/auth/github/callback?code=x&state=y')->assertRedirect('/apps/create');
    expect($user->fresh()->github_id)->toBe('42');
});

it('ignores a return path that leaves the site', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->get('/auth/github?next=//evil.example/x');

    expect(session('url.intended'))->toBeNull();
});

it('sends the user to GitHub with repo and webhook scopes', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $response = $this->actingAs($user)->get('/auth/github');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toStartWith('https://github.com/login/oauth/authorize')
        ->toContain('scope=repo%2Cadmin%3Arepo_hook&')->toContain('state=');
});

it('stores the GitHub token encrypted for the signed-in user', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $gitHubUser = (new GitHubUser)->setToken('gho_secret')->setApprovedScopes(['repo', 'admin:repo_hook'])
        ->map(['id' => 42, 'nickname' => 'octo']);
    Socialite::shouldReceive('driver->user')->andReturn($gitHubUser);

    $this->actingAs($user)->get('/auth/github/callback?code=x&state=y')->assertRedirect();

    $account = SourceControlAccount::query()->sole();
    expect($account->user_id)->toBe($user->id)
        ->and($account->username)->toBe('octo')
        ->and($account->token)->toBe('gho_secret')
        ->and(DB::table('source_control_accounts')->value('token'))->not->toContain('gho_secret');
    expect(AuditLog::query()->where('action', 'github.connected')->exists())->toBeTrue()
        ->and(SecurityEvent::query()->where('type', 'github.connected')->where('user_id', $user->id)->exists())->toBeTrue();
});

it('returns to settings with a message when GitHub sign-in fails', function () {
    $user = User::factory()->withPersonalTeam()->create();
    Socialite::shouldReceive('driver->user')->andThrow(new InvalidStateException);

    $this->actingAs($user)->get('/auth/github/callback?code=x&state=bad')->assertRedirect('/settings/github');
    expect(SourceControlAccount::query()->exists())->toBeFalse();
});

it('disconnects GitHub', function () {
    $user = User::factory()->withPersonalTeam()->create();
    connectGitHub($user);

    $this->actingAs($user)->delete('/settings/github')->assertRedirect();

    expect(SourceControlAccount::query()->exists())->toBeFalse()
        ->and(SecurityEvent::query()->where('type', 'github.disconnected')->exists())->toBeTrue();
});

it('shows the connection on the settings page without the token', function () {
    $user = User::factory()->withPersonalTeam()->create();
    connectGitHub($user);

    $this->actingAs($user)->get('/settings/github')
        ->assertInertia(fn ($page) => $page->component('settings/github')->where('github.username', 'octo'))
        ->assertDontSee('gho_secret');
});

it('lists repositories and branches for a connected user', function () {
    $user = User::factory()->withPersonalTeam()->create();
    connectGitHub($user);
    Http::fake([
        'api.github.com/user/repos*' => Http::response([['full_name' => 'acme/shop', 'private' => true, 'default_branch' => 'main']]),
        'api.github.com/repos/acme/shop/branches*' => Http::response([['name' => 'main']]),
    ]);

    $this->actingAs($user)->getJson('/github/repositories')
        ->assertOk()->assertExactJson(['repositories' => [['fullName' => 'acme/shop', 'private' => true, 'defaultBranch' => 'main']]]);
    $this->actingAs($user)->getJson('/github/repositories/acme/shop/branches')
        ->assertOk()->assertExactJson(['branches' => ['main']]);
});

it('asks to connect GitHub before listing repositories', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->getJson('/github/repositories')->assertStatus(409)->assertJson(['message' => 'Connect GitHub first.']);
});

it('adds a deploy key and push webhook when an app uses a GitHub repository', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);
    connectGitHub($owner);
    Http::fake([
        'api.github.com/repos/acme/shop/keys' => Http::response(['id' => 77], 201),
        'api.github.com/repos/acme/shop/hooks' => Http::response(['id' => 99], 201),
    ]);

    $this->actingAs($owner)->post('/apps', [
        'name' => 'shop', 'server' => $server->ulid, 'type' => 'auto', 'database' => 'mysql', 'branch' => 'main',
        'repository_url' => 'git@github.com:acme/shop.git', 'repository_full_name' => 'acme/shop',
    ])->assertRedirect();

    $app = Application::withoutTeamScope()->sole();
    expect($app->repository_provider)->toBe('github')
        ->and($app->github_deploy_key_id)->toBe(77)
        ->and($app->github_hook_id)->toBe(99);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/keys') && $r['key'] === $app->deploy_key_public);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/hooks') && $r['config']['secret'] === $app->webhook_secret
        && $r['config']['url'] === url("/webhooks/github/{$app->ulid}"));
});

it('rolls the app back and removes the deploy key when the webhook cannot be added', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);
    connectGitHub($owner);
    Http::fake([
        'api.github.com/repos/acme/shop/keys' => Http::response(['id' => 77], 201),
        'api.github.com/repos/acme/shop/keys/77' => Http::response(null, 204),
        'api.github.com/repos/acme/shop/hooks' => Http::response(['message' => 'Not Found'], 404),
    ]);

    $this->actingAs($owner)->post('/apps', [
        'name' => 'shop', 'server' => $server->ulid, 'type' => 'auto', 'database' => 'mysql', 'branch' => 'main',
        'repository_url' => 'git@github.com:acme/shop.git', 'repository_full_name' => 'acme/shop',
    ])->assertSessionHasErrors(['repository_full_name' => "GitHub can't find acme/shop, or your connection can't manage it."]);

    expect(Application::withoutTeamScope()->withTrashed()->exists())->toBeFalse();
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/keys/77'));
});

it('requires a GitHub connection to use a GitHub repository', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);

    $this->actingAs($owner)->post('/apps', [
        'name' => 'shop', 'server' => $server->ulid, 'type' => 'auto', 'database' => 'mysql', 'branch' => 'main',
        'repository_url' => 'git@github.com:acme/shop.git', 'repository_full_name' => 'acme/shop',
    ])->assertSessionHasErrors(['repository_full_name' => 'Connect GitHub to use this repository.']);
});
