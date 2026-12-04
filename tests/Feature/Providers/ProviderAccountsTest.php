<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    confirmedIdentity(); // these tests are about other things than the step-up check
    Http::preventStrayRequests();
    Queue::fake([SyncProviderCatalog::class]);
});

/** @return array{0: Team, 1: User} */
function teamWithOwner(): array
{
    $owner = User::factory()->withPersonalTeam()->create();

    return [$owner->personalTeam(), $owner];
}

it('lets an owner add a DigitalOcean token and never shows it again', function () {
    Http::fake(['api.digitalocean.com/v2/account' => Http::response(['account' => ['status' => 'active']])]);
    [$team, $owner] = teamWithOwner();

    $this->actingAs($owner)
        ->post("/teams/{$team->ulid}/providers", ['type' => 'digitalocean', 'name' => 'Main DO', 'token' => 'dop_v1_secret'])
        ->assertRedirect();

    $account = ProviderAccount::query()->sole();
    expect($account->team_id)->toBe($team->id)
        ->and($account->token())->toBe('dop_v1_secret')
        ->and($account->last_validated_at)->not->toBeNull();
    Queue::assertPushed(SyncProviderCatalog::class, fn ($job) => $job->type === ProviderType::DigitalOcean);
    expect(AuditLog::query()->where('action', 'provider_account.created')->exists())->toBeTrue();

    $this->actingAs($owner)->get("/teams/{$team->ulid}/providers")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('teams/providers')
            ->has('accounts', 1)
            ->where('accounts.0.name', 'Main DO')
            ->missing('accounts.0.credentials'))
        ->assertDontSee('dop_v1_secret');
});

it('rejects a token the provider does not accept', function () {
    Http::fake(['api.digitalocean.com/v2/account' => Http::response(['id' => 'unauthorized'], 401)]);
    [$team, $owner] = teamWithOwner();

    $this->actingAs($owner)
        ->post("/teams/{$team->ulid}/providers", ['type' => 'digitalocean', 'name' => 'Main', 'token' => 'bad'])
        ->assertSessionHasErrors(['token' => 'That token was rejected by DigitalOcean.']);

    expect(ProviderAccount::query()->count())->toBe(0);
});

it('requires the manage providers permission and hides other teams', function () {
    [$team] = teamWithOwner();
    $dev = User::factory()->withPersonalTeam()->create();
    $team->members()->attach($dev->id, ['role' => TeamRole::Developer->value]);
    $stranger = User::factory()->withPersonalTeam()->create();

    $this->actingAs($dev)->post("/teams/{$team->ulid}/providers", ['type' => 'fake', 'name' => 'x', 'token' => 't'])
        ->assertForbidden();
    $this->actingAs($stranger)->get("/teams/{$team->ulid}/providers")->assertNotFound();
});

it("cannot delete another team's provider account", function () {
    [$team, $owner] = teamWithOwner();
    [$otherTeam] = teamWithOwner();
    $theirs = ProviderAccount::query()->create([
        'team_id' => $otherTeam->id, 'type' => ProviderType::Fake, 'name' => 'Theirs', 'credentials' => ['token' => 't'],
    ]);

    $this->actingAs($owner)->delete("/teams/{$team->ulid}/providers/{$theirs->ulid}")->assertNotFound();

    expect($theirs->fresh())->not->toBeNull();
});

it('refuses to delete an account that servers still use', function () {
    [$team, $owner] = teamWithOwner();
    $account = ProviderAccount::query()->create([
        'team_id' => $team->id, 'type' => ProviderType::Fake, 'name' => 'Used', 'credentials' => ['token' => 't'],
    ]);
    Server::factory()->create(['team_id' => $team->id, 'provider_account_id' => $account->id]);

    $this->actingAs($owner)->delete("/teams/{$team->ulid}/providers/{$account->ulid}")
        ->assertSessionHasErrors(['account' => 'Delete or move the servers using this account first.']);

    expect($account->fresh())->not->toBeNull();
});

it('lets only super admins manage platform accounts', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->post('/admin/providers', ['type' => 'fake', 'name' => 'P', 'token' => 't'])->assertForbidden();

    $this->actingAs($admin)->post('/admin/providers', ['type' => 'fake', 'name' => 'Platform fake', 'token' => 't'])
        ->assertRedirect();

    expect(ProviderAccount::query()->sole()->isPlatform())->toBeTrue();
    $this->actingAs($admin)->get('/admin/providers')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/providers')->has('accounts', 1));
});

it('does not list platform accounts to teams', function () {
    [$team, $owner] = teamWithOwner();
    ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Fake, 'name' => 'Platform', 'credentials' => ['token' => 't']]);

    $this->actingAs($owner)->get("/teams/{$team->ulid}/providers")
        ->assertInertia(fn (AssertableInertia $page) => $page->has('accounts', 0));
});
