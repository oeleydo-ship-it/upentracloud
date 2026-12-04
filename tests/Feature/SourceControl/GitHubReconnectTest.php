<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Servers\Models\Server;
use App\Domains\SourceControl\Models\SourceControlAccount;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function linkGitHubAccount(User $user): SourceControlAccount
{
    return SourceControlAccount::query()->create([
        'user_id' => $user->id, 'provider' => 'github', 'provider_user_id' => '42',
        'username' => 'octo', 'token' => 'gho_secret', 'scopes' => 'repo,admin:repo_hook',
    ]);
}

beforeEach(function () {
    config(['services.github.client_id' => 'env-client-id', 'services.github.client_secret' => 'env-client-secret']);
});

// Failed-load state.

it('tells the page to reconnect when GitHub rejects the stored token', function () {
    $user = User::factory()->withPersonalTeam()->create();
    linkGitHubAccount($user);
    Http::fake(['api.github.com/user/repos*' => Http::response(['message' => 'Bad credentials'], 401)]);

    $this->actingAs($user)->getJson('/github/repositories')
        ->assertStatus(409)
        ->assertJson(['reconnect' => true])
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'Reconnect GitHub'));
});

it('tells the page to reconnect when the stored token can no longer be decrypted', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $account = linkGitHubAccount($user);
    DB::table('source_control_accounts')->where('id', $account->id)->update(['token' => 'not-an-encrypted-payload']);
    Http::fake();

    $this->actingAs($user)->getJson('/github/repositories')
        ->assertStatus(409)
        ->assertJson(['reconnect' => true]);
    Http::assertNothingSent();
});

it('keeps a GitHub outage apart from a broken connection', function () {
    $user = User::factory()->withPersonalTeam()->create();
    linkGitHubAccount($user);
    Http::fake(['api.github.com/user/repos*' => Http::response('', 503)]);

    $this->actingAs($user)->getJson('/github/repositories')
        ->assertStatus(502)
        ->assertJson(['reconnect' => false])
        ->assertJsonStructure(['message']);
});

it('says to connect GitHub when there is no connection', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->getJson('/github/repositories')
        ->assertStatus(409)->assertJson(['message' => 'Connect GitHub first.', 'reconnect' => true]);
});

// Disconnect.

it('revokes the grant at GitHub when disconnecting', function () {
    $user = User::factory()->withPersonalTeam()->create();
    linkGitHubAccount($user);
    Http::fake(['api.github.com/applications/env-client-id/grant' => Http::response(null, 204)]);

    $this->actingAs($user)->delete('/settings/github')->assertRedirect();

    expect(SourceControlAccount::query()->exists())->toBeFalse();
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE'
        && $r->url() === 'https://api.github.com/applications/env-client-id/grant'
        && $r['access_token'] === 'gho_secret'
        && $r->hasHeader('Authorization', 'Basic '.base64_encode('env-client-id:env-client-secret')));
});

it('still disconnects when GitHub cannot revoke the grant, and says so', function () {
    $user = User::factory()->withPersonalTeam()->create();
    linkGitHubAccount($user);
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

    $this->actingAs($user)->delete('/settings/github')->assertRedirect()
        ->assertInertiaFlash('toast.type', 'warning')
        ->assertInertiaFlash('toast.message', "GitHub disconnected. Existing apps keep deploying on push with their own deploy keys and webhooks. GitHub didn't confirm revoking Upentra's access: remove it at github.com/settings/applications.");

    expect(SourceControlAccount::query()->exists())->toBeFalse();
});

it('disconnects without calling GitHub when the stored token is unreadable', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $account = linkGitHubAccount($user);
    DB::table('source_control_accounts')->where('id', $account->id)->update(['token' => 'garbage']);
    Http::fake();

    $this->actingAs($user)->delete('/settings/github')->assertRedirect();

    expect(SourceControlAccount::query()->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('shows how many apps deploy from GitHub so the disconnect warning can name them', function () {
    $user = User::factory()->withPersonalTeam()->create();
    linkGitHubAccount($user);
    $server = Server::factory()->ready()->create(['team_id' => $user->current_team_id]);
    Application::factory()->count(2)->create([
        'team_id' => $user->current_team_id, 'server_id' => $server->id,
        'repository_provider' => 'github', 'repository_full_name' => 'acme/shop',
    ]);

    $this->actingAs($user)->get('/settings/github')
        ->assertInertia(fn ($page) => $page->where('github.username', 'octo')->where('githubApps', 2));
});

// Reconnect and switching accounts.

it('reconnects the same account without forcing the account chooser', function () {
    $user = User::factory()->withPersonalTeam()->create();
    linkGitHubAccount($user);

    $location = $this->actingAs($user)->get('/auth/github?next=/apps/create')->headers->get('Location');

    expect($location)->toStartWith('https://github.com/login/oauth/authorize')->not->toContain('prompt=');
});

it('lets the user pick another GitHub account when connecting after a disconnect', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $location = $this->actingAs($user)->get('/auth/github')->headers->get('Location');

    expect($location)->toContain('prompt=select_account');
});

it('lets the user pick another GitHub account on request', function () {
    $user = User::factory()->withPersonalTeam()->create();
    linkGitHubAccount($user);

    $location = $this->actingAs($user)->get('/auth/github?switch=1')->headers->get('Location');

    expect($location)->toContain('prompt=select_account');
});
