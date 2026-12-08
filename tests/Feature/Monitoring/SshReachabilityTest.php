<?php

declare(strict_types=1);

use App\Domains\Monitoring\Jobs\CheckSshPort;
use App\Domains\Monitoring\Jobs\CheckSshPorts;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Presenters\ServerPresenter;
use App\Domains\Servers\Testing\FakePortProbe;
use App\Domains\Ssh\Exceptions\SshUnreachable;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Bus;

function reachabilityServer(): Server
{
    $owner = User::factory()->withPersonalTeam()->create();

    return Server::factory()->byo('169.58.131.57')->create(['team_id' => $owner->current_team_id, 'status' => ServerStatus::Ready]);
}

function checkSshTimes(Server $server, int $times): void
{
    for ($i = 0; $i < $times; $i++) {
        app()->call([new CheckSshPort($server->id), 'handle']);
    }
}

it('checks the SSH port of every ready server every five minutes', function () {
    Bus::fake([CheckSshPort::class]);
    $ready = reachabilityServer();
    Server::factory()->byo()->create(['status' => ServerStatus::Provisioning]);

    (new CheckSshPorts)->handle();

    Bus::assertDispatchedTimes(CheckSshPort::class, 1);
    Bus::assertDispatched(CheckSshPort::class, fn (CheckSshPort $job) => $job->serverId === $ready->id);

    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->description, 'SSH reachability'));
    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('*/5 * * * *');
});

it('flags a server SSH unreachable after three failed checks, and alerts the team', function () {
    FakePortProbe::install()->fail(SshUnreachable::TIMEOUT);
    $server = reachabilityServer();

    checkSshTimes($server, 2);
    expect($server->fresh()->ssh_unreachable_since)->toBeNull();

    checkSshTimes($server, 1);
    $fresh = $server->fresh();

    expect($fresh->status)->toBe(ServerStatus::Ready) // the box is up: not offline
        ->and($fresh->ssh_unreachable_since)->not->toBeNull()
        ->and($fresh->ssh_unreachable_reason)->toBe('Port 22 timed out. Check the firewall (ufw, fail2ban or your provider\'s) or the SSH port in Settings.')
        ->and($fresh->events()->latest('id')->first()?->message)->toStartWith('SSH unreachable: port 22 timed out');

    $alert = Alert::withoutGlobalScopes()->where('fingerprint', "ssh:{$server->id}")->first();
    expect($alert)->not->toBeNull()
        ->and($alert->title)->toBe("Upentra can't reach {$server->name} over SSH")
        ->and($alert->resolved_at)->toBeNull();

    $summary = app(ServerPresenter::class)->summary($fresh);
    expect($summary['statusLabel'])->toBe('SSH unreachable')
        ->and($summary['sshUnreachable']['reason'])->toContain('Port 22 timed out');
});

it('says the port refused when nothing listens on it', function () {
    FakePortProbe::install()->fail(SshUnreachable::REFUSED);
    $server = reachabilityServer();

    checkSshTimes($server, 3);

    expect($server->fresh()->ssh_unreachable_reason)->toStartWith('Port 22 refused the connection');
});

it('clears the flag and resolves the alert when SSH answers again', function () {
    $probe = FakePortProbe::install()->fail(SshUnreachable::TIMEOUT);
    $server = reachabilityServer();
    checkSshTimes($server, 3);

    $probe->succeed();
    checkSshTimes($server, 1);
    $fresh = $server->fresh();

    expect($fresh->ssh_unreachable_since)->toBeNull()
        ->and($fresh->ssh_unreachable_reason)->toBeNull()
        ->and($fresh->events()->latest('id')->first()?->message)->toBe('SSH reachable again on port 22')
        ->and(Alert::withoutGlobalScopes()->where('fingerprint', "ssh:{$server->id}")->first()?->resolved_at)->not->toBeNull()
        ->and(app(ServerPresenter::class)->summary($fresh)['statusLabel'])->toBe('Ready');
});

it('resets the count when a check succeeds in between', function () {
    $probe = FakePortProbe::install()->fail(SshUnreachable::TIMEOUT);
    $server = reachabilityServer();

    checkSshTimes($server, 2);
    $probe->succeed();
    checkSshTimes($server, 1);
    $probe->fail(SshUnreachable::TIMEOUT);
    checkSshTimes($server, 2);

    expect($server->fresh()->ssh_unreachable_since)->toBeNull();
});

it('probes the port the server is set to', function () {
    $probe = FakePortProbe::install();
    $server = reachabilityServer();
    $server->forceFill(['ssh_port' => 2222])->save();

    checkSshTimes($server, 1);

    expect($probe->checked)->toBe([['169.58.131.57', 2222]]);
});

it('checks again right away when the SSH port is changed', function () {
    confirmedIdentity();
    Bus::fake([CheckSshPort::class]);
    $server = reachabilityServer();
    $owner = User::query()->where('current_team_id', $server->team_id)->firstOrFail();

    $this->actingAs($owner)->patch("/servers/{$server->ulid}/ssh-port", ['ssh_port' => 2222])->assertRedirect();

    Bus::assertDispatched(CheckSshPort::class, fn (CheckSshPort $job) => $job->serverId === $server->id);
});
