<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Drivers\FakeProvider;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Provisioning\Steps\RunProvisioningScript;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Support\Facades\Bus;

/** @return array{0: User, 1: Server} */
function readyProviderServer(): array
{
    $owner = User::factory()->withPersonalTeam()->create();
    $account = ProviderAccount::query()->create([
        'team_id' => $owner->current_team_id, 'type' => ProviderType::Fake, 'name' => 'Fake', 'credentials' => ['token' => 't'],
    ]);
    $fake = app(FakeProvider::class);
    $remote = $fake->createServer(new CreateServerData('web-1', 'fake-1', 'small', ''));
    $fake->getServer($remote->id);

    $server = Server::factory()->ready()->create([
        'team_id' => $owner->current_team_id,
        'provider_account_id' => $account->id,
        'provider_server_id' => $remote->id,
    ]);

    return [$owner, $server];
}

/** @return array{0: User, 1: Server} */
function readyByoServer(): array
{
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->byo()->create(['team_id' => $owner->current_team_id, 'status' => ServerStatus::Ready]);

    return [$owner, $server];
}

beforeEach(fn () => $this->ssh = FakeSshService::install());

it('reboots a provider server through the provider', function () {
    [$owner, $server] = readyProviderServer();

    $this->actingAs($owner)->post("/servers/{$server->ulid}/reboot")->assertRedirect();

    expect(app(FakeProvider::class)->actions())->toContain("reboot:{$server->provider_server_id}")
        ->and(AuditLog::query()->where('action', 'server.rebooted')->exists())->toBeTrue();
});

it('reboots a BYO server over SSH', function () {
    [$owner, $server] = readyByoServer();

    $this->actingAs($owner)->post("/servers/{$server->ulid}/reboot")->assertRedirect();

    $this->ssh->assertRan('shutdown -r now');
});

it('powers a provider server off and on again', function () {
    [$owner, $server] = readyProviderServer();

    $this->actingAs($owner)->post("/servers/{$server->ulid}/power-off")->assertRedirect();
    expect($server->fresh()->status)->toBe(ServerStatus::Offline);

    $this->actingAs($owner)->post("/servers/{$server->ulid}/power-on")->assertRedirect();
    expect($server->fresh()->status)->toBe(ServerStatus::Ready)
        ->and(app(FakeProvider::class)->actions())->toBe(["power_off:{$server->provider_server_id}", "power_on:{$server->provider_server_id}"]);
});

it('explains that BYO servers have no power controls', function () {
    [$owner, $server] = readyByoServer();

    $this->actingAs($owner)->post("/servers/{$server->ulid}/power-off")
        ->assertSessionHasErrors(['server' => 'Power controls need a provider. Reboot works over SSH.']);
});

it('deletes a provider server at the provider and hides it', function () {
    [$owner, $server] = readyProviderServer();

    $this->actingAs($owner)->delete("/servers/{$server->ulid}")->assertRedirect('/servers');

    $server = Server::withoutTeamScope()->withTrashed()->findOrFail($server->id);
    expect($server->status)->toBe(ServerStatus::Deleted)
        ->and($server->trashed())->toBeTrue()
        ->and(app(FakeProvider::class)->actions())->toContain("delete:{$server->provider_server_id}")
        ->and(AuditLog::query()->where('action', 'server.deleted')->exists())->toBeTrue();
});

it('finishes deleting when the provider already removed the VM', function () {
    [$owner, $server] = readyProviderServer();
    $server->forceFill(['provider_server_id' => 'gone-already'])->save();

    $this->actingAs($owner)->delete("/servers/{$server->ulid}")->assertRedirect('/servers');

    expect(Server::withoutTeamScope()->withTrashed()->findOrFail($server->id)->status)->toBe(ServerStatus::Deleted);
});

it('disconnects a BYO server and gives up access to it', function () {
    [$owner, $server] = readyByoServer();
    $server->forceFill(['agent_token_hash' => str_repeat('a', 64)])->save();
    SshKey::query()->create([
        'server_id' => $server->id, 'public_key' => 'ssh-ed25519 AAAA upentra test-box', 'private_key' => 'k', 'fingerprint' => 'f',
    ]);

    $this->actingAs($owner)->delete("/servers/{$server->ulid}")->assertRedirect('/servers');

    $server = Server::withoutTeamScope()->withTrashed()->findOrFail($server->id);
    expect($server->status)->toBe(ServerStatus::Deleted)
        ->and($server->agent_token_hash)->toBeNull()
        ->and(SshKey::query()->where('server_id', $server->id)->exists())->toBeFalse()
        ->and(app(FakeProvider::class)->actions())->toBe([]);
    $this->ssh->assertRan('upentra-agent.timer');
    $this->ssh->assertRan("grep -vxF 'ssh-ed25519 AAAA upentra test-box'");
});

it('still disconnects when the server cannot be reached', function () {
    [$owner, $server] = readyByoServer();
    $this->ssh->failConnections();

    $this->actingAs($owner)->delete("/servers/{$server->ulid}")->assertRedirect('/servers');

    expect(Server::withoutTeamScope()->withTrashed()->findOrFail($server->id)->status)->toBe(ServerStatus::Deleted);
});

it('shows provider errors as a message instead of an error page', function () {
    [$owner, $server] = readyProviderServer();
    $server->forceFill(['provider_server_id' => 'missing-at-provider'])->save();

    $this->actingAs($owner)->post("/servers/{$server->ulid}/reboot")
        ->assertSessionHasErrors(['server' => 'That server no longer exists at the provider.']);
});

it('retries only failed servers', function () {
    Bus::fake([RunProvisioningScript::class]);
    [$owner, $server] = readyProviderServer();

    $this->actingAs($owner)->post("/servers/{$server->ulid}/retry")
        ->assertSessionHasErrors(['server' => 'Only a failed server can be retried.']);

    $server->forceFill(['status' => ServerStatus::Failed, 'failed_step' => 'run-provisioning-script'])->save();
    $this->actingAs($owner)->post("/servers/{$server->ulid}/retry")->assertRedirect();

    expect($server->fresh()->status)->toBe(ServerStatus::Provisioning);
    Bus::assertDispatched(RunProvisioningScript::class);
});

it('requires the manage servers permission and hides other teams', function () {
    [$owner, $server] = readyProviderServer();
    $dev = User::factory()->withPersonalTeam()->create();
    $owner->currentTeam->members()->attach($dev->id, ['role' => TeamRole::Developer->value]);
    $dev->forceFill(['current_team_id' => $owner->current_team_id])->save();
    $stranger = User::factory()->withPersonalTeam()->create();

    foreach (['reboot', 'power-off', 'power-on', 'retry'] as $action) {
        $this->actingAs($dev)->post("/servers/{$server->ulid}/{$action}")->assertForbidden();
        $this->actingAs($stranger)->post("/servers/{$server->ulid}/{$action}")->assertNotFound();
    }
    $this->actingAs($dev)->delete("/servers/{$server->ulid}")->assertForbidden();
    $this->actingAs($stranger)->delete("/servers/{$server->ulid}")->assertNotFound();

    expect($server->fresh()->status)->toBe(ServerStatus::Ready);
});

it('does not re-provision a server whose delete failed', function () {
    Bus::fake([RunProvisioningScript::class]);
    [$owner, $server] = readyProviderServer();
    $server->forceFill(['status' => ServerStatus::Failed, 'failed_step' => 'delete'])->save();

    $this->actingAs($owner)->post("/servers/{$server->ulid}/retry")
        ->assertSessionHasErrors(['server' => 'Deleting this server failed. Delete it again to finish removing it.']);

    Bus::assertNothingDispatched();
    expect($server->fresh()->status)->toBe(ServerStatus::Failed);
});

it('forgets a missed heartbeat when the server is powered on or off from the panel', function () {
    [$owner, $server] = readyProviderServer();
    $server->forceFill(['status' => ServerStatus::Offline, 'unreachable_since' => now()->subMinutes(5)])->save();

    $this->actingAs($owner)->post("/servers/{$server->ulid}/power-on")->assertRedirect();
    expect($server->fresh()->unreachable_since)->toBeNull();

    $server->forceFill(['unreachable_since' => now()])->save(); // stale marker from an earlier outage
    $this->actingAs($owner)->post("/servers/{$server->ulid}/power-off")->assertRedirect();
    expect($server->fresh()->unreachable_since)->toBeNull();
});

it('refuses to delete a server that still has apps, so their DNS records are not left behind', function () {
    [$owner, $server] = readyProviderServer();
    Application::factory()->create(['server_id' => $server->id, 'team_id' => $server->team_id, 'name' => 'shop']);

    $this->actingAs($owner)->delete("/servers/{$server->ulid}")
        ->assertSessionHasErrors(['server' => 'Delete the 1 app on this server first. Deleting an app also removes its DNS record.']);

    expect($server->fresh()->status)->toBe(ServerStatus::Ready);
});
