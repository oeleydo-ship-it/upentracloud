<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSnapshot;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->ssh = FakeSshService::install();
    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
});

function restorableSnapshot(Server $server, string $name = 'webtest-os-2026-12-03'): ServerSnapshot
{
    return ServerSnapshot::query()->create(['team_id' => $server->team_id, 'server_id' => $server->id, 'name' => $name, 'status' => 'completed']);
}

function restorableProviderServer(int $teamId, ProviderType $type, string $providerId): Server
{
    $account = ProviderAccount::query()->create(['team_id' => $teamId, 'type' => $type, 'name' => 'Prod', 'credentials' => ['token' => 'secret-token']]);

    return Server::factory()->create([
        'team_id' => $teamId,
        'name' => 'web-1',
        'provider_account_id' => $account->id,
        'provider_type' => $type,
        'provider_server_id' => $providerId,
        'mode' => ServerMode::OwnProvider,
        'status' => ServerStatus::Ready,
    ]);
}

test('a custom server is restored from its archive over SSH, keeping its SSH settings', function () {
    $server = Server::factory()->create(['team_id' => $this->team->id, 'name' => 'webtest', 'mode' => ServerMode::Byo, 'status' => ServerStatus::Ready]);
    $snapshot = restorableSnapshot($server);

    $this->actingAs($this->user)
        ->post("/backups/snapshots/{$snapshot->ulid}/restore", ['confirm' => 'webtest'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->ssh->assertRan("tar -xzf '/var/backups/upentra/webtest-os-2026-12-03.tar.gz' -C / --exclude=etc/ssh");
    $this->ssh->assertRan('nginx -t && systemctl reload nginx');
    expect(AuditLog::query()->where('action', 'server.snapshot_restored')->exists())->toBeTrue();
});

test('restoring needs the server name typed to confirm', function () {
    $server = Server::factory()->create(['team_id' => $this->team->id, 'name' => 'webtest', 'mode' => ServerMode::Byo, 'status' => ServerStatus::Ready]);
    $snapshot = restorableSnapshot($server);

    $this->actingAs($this->user)
        ->post("/backups/snapshots/{$snapshot->ulid}/restore", ['confirm' => 'web'])
        ->assertSessionHasErrors(['confirm' => 'Type webtest to confirm.']);

    expect($this->ssh->commands)->toBe([]);
});

test('a missing archive is reported, not silently skipped', function () {
    $server = Server::factory()->create(['team_id' => $this->team->id, 'name' => 'webtest', 'mode' => ServerMode::Byo, 'status' => ServerStatus::Ready]);
    $snapshot = restorableSnapshot($server);
    $this->ssh->respondTo('/tar -xzf/', new CommandResult(3, '', false));

    $this->actingAs($this->user)
        ->post("/backups/snapshots/{$snapshot->ulid}/restore", ['confirm' => 'webtest'])
        ->assertSessionHasErrors(['confirm' => "The backup archive isn't on webtest anymore."]);
});

test('a DigitalOcean droplet is restored from its snapshot image', function () {
    Http::fake([
        'api.digitalocean.com/v2/droplets/998877/snapshots*' => Http::response(['snapshots' => [
            ['id' => 111, 'name' => 'other'],
            ['id' => 555, 'name' => 'pre-upgrade'],
        ]]),
        'api.digitalocean.com/v2/droplets/998877/actions' => Http::response(['action' => ['id' => 9, 'type' => 'restore']], 201),
    ]);
    $server = restorableProviderServer($this->team->id, ProviderType::DigitalOcean, '998877');
    $snapshot = restorableSnapshot($server, 'pre-upgrade');

    $this->actingAs($this->user)
        ->post("/backups/snapshots/{$snapshot->ulid}/restore", ['confirm' => 'web-1'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    Http::assertSent(fn (HttpClientRequest $r) => str_ends_with($r->url(), '/droplets/998877/actions')
        && $r['type'] === 'restore' && $r['image'] === 555);
});

test('a Hetzner server is rebuilt from the snapshot taken of it', function () {
    Http::fake([
        'api.hetzner.cloud/v1/images*' => Http::response(['images' => [
            ['id' => 700, 'description' => 'pre-upgrade', 'created_from' => ['id' => 1]],
            ['id' => 777, 'description' => 'pre-upgrade', 'created_from' => ['id' => 4242]],
        ]]),
        'api.hetzner.cloud/v1/servers/4242/actions/rebuild' => Http::response(['action' => ['id' => 9]], 201),
    ]);
    $server = restorableProviderServer($this->team->id, ProviderType::Hetzner, '4242');
    $snapshot = restorableSnapshot($server, 'pre-upgrade');

    $this->actingAs($this->user)
        ->post("/backups/snapshots/{$snapshot->ulid}/restore", ['confirm' => 'web-1'])
        ->assertSessionHasNoErrors();

    Http::assertSent(fn (HttpClientRequest $r) => str_ends_with($r->url(), '/servers/4242/actions/rebuild') && $r['image'] === '777');
});

test('a snapshot the provider no longer has is reported', function () {
    Http::fake(['api.digitalocean.com/v2/droplets/998877/snapshots*' => Http::response(['snapshots' => []])]);
    $server = restorableProviderServer($this->team->id, ProviderType::DigitalOcean, '998877');
    $snapshot = restorableSnapshot($server, 'pre-upgrade');

    $this->actingAs($this->user)
        ->post("/backups/snapshots/{$snapshot->ulid}/restore", ['confirm' => 'web-1'])
        ->assertSessionHasErrors(['confirm' => "DigitalOcean doesn't have the snapshot pre-upgrade anymore."]);

    Http::assertNotSent(fn (HttpClientRequest $r) => $r->method() === 'POST');
});

test('only members who manage the server may restore it', function () {
    $server = Server::factory()->create(['team_id' => $this->team->id, 'name' => 'webtest', 'mode' => ServerMode::Byo, 'status' => ServerStatus::Ready]);
    $snapshot = restorableSnapshot($server);
    $developer = serverMember($server, TeamRole::Developer);

    $this->actingAs($developer)
        ->post("/backups/snapshots/{$snapshot->ulid}/restore", ['confirm' => 'webtest'])
        ->assertForbidden();

    expect($this->ssh->commands)->toBe([]);
});

test("another team's snapshot can't be restored", function () {
    $other = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->create(['team_id' => $other->currentTeam->id, 'name' => 'webtest', 'mode' => ServerMode::Byo, 'status' => ServerStatus::Ready]);
    $snapshot = restorableSnapshot($server);

    $this->actingAs($this->user)
        ->post("/backups/snapshots/{$snapshot->ulid}/restore", ['confirm' => 'webtest'])
        ->assertNotFound();
});

test('a server that is not ready is not restored', function () {
    $server = Server::factory()->create(['team_id' => $this->team->id, 'name' => 'webtest', 'mode' => ServerMode::Byo, 'status' => ServerStatus::Provisioning]);
    $snapshot = restorableSnapshot($server);

    $this->actingAs($this->user)
        ->post("/backups/snapshots/{$snapshot->ulid}/restore", ['confirm' => 'webtest'])
        ->assertSessionHasErrors(['confirm' => 'webtest must be ready before it can be restored.']);
});

test('the backups page offers restore on each snapshot', function () {
    $server = Server::factory()->create(['team_id' => $this->team->id, 'name' => 'webtest', 'mode' => ServerMode::Byo, 'status' => ServerStatus::Ready]);
    restorableSnapshot($server);

    $this->actingAs($this->user)->get('/backups')
        ->assertInertia(fn ($page) => $page->where('snapshots.0.canRestore', true)->where('snapshots.0.replacesDisk', false));
});
