<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Monitoring\Jobs\CheckSshPort;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Testing\FakePortProbe;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Exceptions\SshUnreachable;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Testing\TestResponse;

const DOCTOR_HOST_KEY = 'SHA256:webtestkey';

/** @return array{0: User, 1: Server} a ready BYO server whose agent reported a minute ago */
function doctorServer(): array
{
    confirmedIdentity();
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->byo('169.58.131.57')->create(['team_id' => $owner->current_team_id, 'status' => ServerStatus::Ready]);
    $server->forceFill(['host_key_fingerprint' => DOCTOR_HOST_KEY, 'last_seen_at' => now()->subMinute()])->save();

    return [$owner, $server];
}

function runDoctor(User $user, Server $server): TestResponse
{
    return test()->actingAs($user)->postJson("/servers/{$server->ulid}/connection-check");
}

it('finds SSH moved to another port by its host key and switches to it', function () {
    FakeSshService::install();
    FakePortProbe::install()->fail(SshUnreachable::TIMEOUT)->answer(2222, DOCTOR_HOST_KEY);
    [$owner, $server] = doctorServer();

    runDoctor($owner, $server)->assertOk()->assertJson([
        'verdict' => 'port_changed',
        'repaired' => true,
        'port' => 2222,
    ]);

    expect($server->fresh()->ssh_port)->toBe(2222)
        ->and($server->fresh()->events()->latest('id')->first()?->message)->toBe('SSH moved from port 22 to 2222 (same host key): Upentra now connects there')
        ->and(AuditLog::query()->where('action', 'server.ssh_port_repaired')->exists())->toBeTrue();
});

it('never switches to a port that answers with a different host key', function () {
    FakePortProbe::install()->fail(SshUnreachable::TIMEOUT)->answer(2222, 'SHA256:someoneelse');
    [$owner, $server] = doctorServer();

    runDoctor($owner, $server)->assertOk()->assertJson(['verdict' => 'blocked', 'repaired' => false]);

    expect($server->fresh()->ssh_port)->toBe(22);
});

it('suggests but does not apply a port when no host key was ever saved', function () {
    FakePortProbe::install()->fail(SshUnreachable::TIMEOUT)->answer(2222, 'SHA256:unknown');
    [$owner, $server] = doctorServer();
    $server->forceFill(['host_key_fingerprint' => null])->save();

    runDoctor($owner, $server)->assertOk()->assertJson(['verdict' => 'port_unconfirmed', 'repaired' => false, 'port' => 2222]);

    expect($server->fresh()->ssh_port)->toBe(22);
});

it('says the port is blocked when the agent reports but SSH times out', function () {
    FakePortProbe::install()->fail(SshUnreachable::TIMEOUT);
    [$owner, $server] = doctorServer();

    $report = runDoctor($owner, $server)->assertOk()->json();

    expect($report['verdict'])->toBe('blocked')
        ->and($report['title'])->toBe('Port 22 is blocked')
        ->and(implode("\n", $report['steps']))->toContain('ufw allow 22/tcp')->toContain('fail2ban-client');
});

it('says SSH is not listening when the port refuses', function () {
    FakePortProbe::install()->fail(SshUnreachable::REFUSED);
    [$owner, $server] = doctorServer();

    runDoctor($owner, $server)->assertOk()->assertJson(['verdict' => 'not_listening']);
});

it('says the server is down when the agent is silent and SSH times out', function () {
    FakePortProbe::install()->fail(SshUnreachable::TIMEOUT);
    [$owner, $server] = doctorServer();
    $server->forceFill(['last_seen_at' => now()->subHour()])->save();

    runDoctor($owner, $server)->assertOk()->assertJson(['verdict' => 'down']);
});

it('reports a healthy connection and clears an SSH unreachable flag', function () {
    FakeSshService::install();
    FakePortProbe::install()->answer(22, DOCTOR_HOST_KEY);
    [$owner, $server] = doctorServer();
    $server->forceFill(['ssh_unreachable_since' => now(), 'ssh_unreachable_reason' => 'x'])->save();

    runDoctor($owner, $server)->assertOk()->assertJson(['verdict' => 'ok']);

    expect($server->fresh()->ssh_unreachable_since)->toBeNull();
});

it('says the key was refused when SSH answers but login fails', function () {
    FakeSshService::install()->throwOnConnect(new SshException('The server refused our key. Check the Upentra key is in /root/.ssh/authorized_keys.'));
    FakePortProbe::install()->answer(22, DOCTOR_HOST_KEY);
    [$owner, $server] = doctorServer();

    runDoctor($owner, $server)->assertOk()->assertJson(['verdict' => 'key_refused']);
});

it('says the host key changed when port 22 answers as a different machine', function () {
    FakePortProbe::install()->answer(22, 'SHA256:different');
    [$owner, $server] = doctorServer();

    runDoctor($owner, $server)->assertOk()->assertJson(['verdict' => 'host_key_changed']);
});

it('is only for server managers', function () {
    FakePortProbe::install();
    [$owner, $server] = doctorServer();
    $dev = User::factory()->withPersonalTeam()->create();
    $owner->currentTeam->members()->attach($dev->id, ['role' => TeamRole::Developer->value]);
    $dev->forceFill(['current_team_id' => $owner->current_team_id])->save();

    runDoctor($dev, $server)->assertForbidden();
});

it('repairs a moved port by itself during the 5-minute SSH check', function () {
    FakePortProbe::install()->fail(SshUnreachable::TIMEOUT)->answer(2222, DOCTOR_HOST_KEY);
    [, $server] = doctorServer();

    for ($i = 0; $i < CheckSshPort::FAILURES_BEFORE_FLAG; $i++) {
        app()->call([new CheckSshPort($server->id), 'handle']);
    }

    $fresh = $server->fresh();
    expect($fresh->ssh_port)->toBe(2222)
        ->and($fresh->ssh_unreachable_since)->toBeNull()
        ->and(Alert::withoutGlobalScopes()->where('fingerprint', "ssh:{$server->id}")->exists())->toBeFalse();
});
