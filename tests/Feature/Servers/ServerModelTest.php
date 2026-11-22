<?php

declare(strict_types=1);

use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Events\ServerStatusChanged;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerEvent;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('records an event and announces each status change', function () {
    Event::fake([ServerStatusChanged::class]);
    $server = Server::factory()->create(['status' => ServerStatus::Pending]);

    $server->transitionTo(ServerStatus::Creating, 'Asking the provider for a server');

    expect($server->fresh()->status)->toBe(ServerStatus::Creating);
    $event = ServerEvent::query()->where('server_id', $server->id)->sole();
    expect($event->from_status)->toBe('pending')
        ->and($event->to_status)->toBe('creating')
        ->and($event->message)->toBe('Asking the provider for a server');
    Event::assertDispatched(ServerStatusChanged::class, fn ($e) => $e->serverUlid === $server->ulid && $e->status === 'creating');
});

it('refuses a disallowed transition and records nothing', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Ready]);

    expect(fn () => $server->transitionTo(ServerStatus::Creating))->toThrow(InvalidArgumentException::class);
    expect($server->fresh()->status)->toBe(ServerStatus::Ready)
        ->and(ServerEvent::query()->count())->toBe(0);
});

it('stores provider credentials encrypted and never serialises them', function () {
    $account = ProviderAccount::query()->create([
        'team_id' => null,
        'type' => ProviderType::DigitalOcean,
        'name' => 'Platform DO',
        'credentials' => ['token' => 'dop_v1_supersecret'],
    ]);

    expect(DB::table('provider_accounts')->value('credentials'))->not->toContain('dop_v1_supersecret')
        ->and($account->fresh()->credentials)->toBe(['token' => 'dop_v1_supersecret'])
        ->and(json_encode($account->toArray()))->not->toContain('supersecret')
        ->and($account->isPlatform())->toBeTrue();
});

it('stores the server private key encrypted', function () {
    $server = Server::factory()->create();
    SshKey::query()->create([
        'server_id' => $server->id,
        'public_key' => 'ssh-ed25519 AAAA test',
        'private_key' => '-----BEGIN OPENSSH PRIVATE KEY-----secret',
        'fingerprint' => 'SHA256:abc',
    ]);

    expect(DB::table('ssh_keys')->value('private_key'))->not->toContain('BEGIN OPENSSH')
        ->and($server->sshKey?->private_key)->toContain('BEGIN OPENSSH')
        ->and(json_encode($server->sshKey?->toArray()))->not->toContain('BEGIN OPENSSH');
});

it('hides other teams servers', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $bob = User::factory()->withPersonalTeam()->create();
    $bobServer = Server::factory()->create(['team_id' => $bob->current_team_id]);

    app(CurrentTeam::class)->set($alice->currentTeam);

    expect(Server::query()->find($bobServer->id))->toBeNull();
});
