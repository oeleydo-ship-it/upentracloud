<?php

declare(strict_types=1);

use App\Domains\Providers\Drivers\FakeProvider;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Provisioning\Steps\CreateProviderServer;
use App\Domains\Servers\Actions\DeleteServer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Exceptions\StaleServerState;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Ssh\KeyGenerator;

it('refuses to overwrite a status another process already changed', function () {
    $server = Server::factory()->ready()->create();
    $stale = Server::withoutTeamScope()->findOrFail($server->id);

    $server->transitionTo(ServerStatus::Offline);

    expect(fn () => $stale->transitionTo(ServerStatus::Deleting))->toThrow(StaleServerState::class);
    expect(Server::withoutTeamScope()->findOrFail($server->id)->status)->toBe(ServerStatus::Offline);
});

it('deletes the VM it just created when the server was deleted mid-create', function () {
    $account = ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Fake, 'name' => 'P', 'credentials' => ['token' => 't']]);
    $server = Server::factory()->create(['provider_account_id' => $account->id, 'status' => ServerStatus::Pending]);
    $pair = (new KeyGenerator)->ed25519('x');
    SshKey::query()->create(['server_id' => $server->id, 'public_key' => $pair['public'], 'private_key' => $pair['private'], 'fingerprint' => $pair['fingerprint']]);

    // The user deletes the server while the provider call is in flight.
    app(FakeProvider::class)->duringCreate(function () use ($server) {
        app(DeleteServer::class)->handle(Server::withoutTeamScope()->findOrFail($server->id));
    });

    (new CreateProviderServer($server->id))->handle();

    expect(app(FakeProvider::class)->serverCount())->toBe(0)
        ->and(Server::withoutTeamScope()->withTrashed()->findOrFail($server->id)->status)->toBe(ServerStatus::Deleted);
});

it('lets a step stop quietly when the server changed under it', function () {
    $account = ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Fake, 'name' => 'P', 'credentials' => ['token' => 't']]);
    $server = Server::factory()->create(['provider_account_id' => $account->id, 'status' => ServerStatus::Pending]);
    $pair = (new KeyGenerator)->ed25519('x');
    SshKey::query()->create(['server_id' => $server->id, 'public_key' => $pair['public'], 'private_key' => $pair['private'], 'fingerprint' => $pair['fingerprint']]);
    app(FakeProvider::class)->duringCreate(function () use ($server) {
        Server::withoutTeamScope()->whereKey($server->id)->update(['status' => ServerStatus::Failed->value]);
    });

    (new CreateProviderServer($server->id))->handle();

    expect(Server::withoutTeamScope()->findOrFail($server->id)->status)->toBe(ServerStatus::Failed);
});
