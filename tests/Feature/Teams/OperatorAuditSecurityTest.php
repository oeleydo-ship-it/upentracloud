<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSecurityScan;
use App\Domains\Servers\Services\SecurityScanner;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    confirmedIdentity(); // these tests are about other things than the step-up check
    Queue::fake();
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = $this->owner->currentTeam;
    $this->server = Server::factory()->ready()->create(['team_id' => $this->team->id, 'name' => 'web-1']);
});

/* --------------------------------------------------------------- operator */

it('gives operators run-time permissions only', function () {
    expect(TeamRole::Operator->can(Permission::OperateServers))->toBeTrue()
        ->and(TeamRole::Operator->can(Permission::Deploy))->toBeTrue()
        ->and(TeamRole::Operator->can(Permission::ManageServers))->toBeFalse()
        ->and(TeamRole::Operator->can(Permission::ManageMembers))->toBeFalse()
        ->and(TeamRole::Operator->can(Permission::ManageBilling))->toBeFalse()
        ->and(TeamRole::Admin->can(Permission::OperateServers))->toBeTrue()
        ->and(TeamRole::Developer->can(Permission::OperateServers))->toBeFalse()
        ->and(TeamRole::assignable())->toContain(TeamRole::Operator);
});

it('lets operators restart services and workers, reboot and handle alerts, but not change config', function () {
    $operator = serverMember($this->server, TeamRole::Operator);
    $worker = Worker::factory()->create(['server_id' => $this->server->id]);
    ServerWentOffline::dispatch($this->server->id);
    $alert = Alert::withoutTeamScope()->sole();

    $this->actingAs($operator)->post(route('servers.services.restart', [$this->server->ulid, 'nginx']))->assertRedirect();
    $this->actingAs($operator)->post(route('servers.workers.control', [$this->server->ulid, $worker->ulid, 'restart']))->assertRedirect();
    $this->actingAs($operator)->post(route('alerts.acknowledge', $alert->ulid))->assertRedirect();
    $this->actingAs($operator)->post(route('servers.reboot', $this->server->ulid))->assertRedirect();

    // Configuration stays with managers.
    $this->actingAs($operator)->post(route('servers.console', $this->server->ulid), ['command' => 'id'])->assertForbidden();
    $this->actingAs($operator)->delete(route('servers.workers.destroy', [$this->server->ulid, $worker->ulid]))->assertForbidden();
    $this->actingAs($operator)->post(route('servers.alert-rules.store', $this->server->ulid), [
        'metric' => 'cpu', 'threshold' => 80, 'duration_minutes' => 5, 'severity' => 'warning',
    ])->assertForbidden();
    $this->actingAs($operator)->get(route('teams.audit-logs.index', $this->team->ulid))->assertForbidden();

    $this->actingAs($operator)->get(route('servers.show', $this->server->ulid))
        ->assertInertia(fn (Assert $page) => $page->where('can.manage', false)->where('can.operate', true));
});

it('can invite an operator', function () {
    onBusinessPlan($this->team);

    $this->actingAs($this->owner)->post(route('teams.invitations.store', $this->team->ulid), [
        'email' => 'ops@example.com', 'role' => 'operator',
    ])->assertSessionHasNoErrors();
});

/* ------------------------------------------------------------------ audit */

it('filters the activity log by area, member and dates, and exports CSV safely', function () {
    Date::setTestNow('2026-11-30 12:00:00');
    $member = serverMember($this->server, TeamRole::Developer);
    $log = fn (string $action, ?User $by, string $at, array $changes = []) => AuditLog::query()->create([
        'team_id' => $this->team->id, 'user_id' => $by?->id, 'action' => $action, 'created_at' => $at, 'changes' => $changes,
    ]);
    $log('server.rebooted', $this->owner, '2026-11-29 10:00:00');
    $log('server.tags_updated', $member, '2026-11-30 09:00:00', ['tags' => '=HYPERLINK("http://evil")']);
    $log('deployment.cancelled', $member, '2026-11-30 10:00:00');
    $log('serverless.thing', $member, '2026-11-30 10:00:00'); // "server" must not match "serverless"
    AuditLog::query()->create(['team_id' => User::factory()->withPersonalTeam()->create()->current_team_id, 'action' => 'server.rebooted']);

    $url = fn (array $q) => route('teams.audit-logs.index', ['team' => $this->team->ulid, ...$q]);

    $this->actingAs($this->owner)->get($url(['action' => 'server']))
        ->assertInertia(fn (Assert $page) => $page->has('logs.data', 2)->where('actionGroups', fn ($g) => collect($g)->contains('deployment')));
    $this->actingAs($this->owner)->get($url(['member' => $member->id, 'from' => '2026-11-30', 'to' => '2026-11-30']))
        ->assertInertia(fn (Assert $page) => $page->has('logs.data', 3));
    $this->actingAs($this->owner)->get($url(['from' => '2026-11-30', 'to' => '2026-11-01']))->assertSessionHasErrors('to');

    $csv = $this->actingAs($this->owner)
        ->get(route('teams.audit-logs.export', ['team' => $this->team->ulid, 'action' => 'server']))
        ->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();

    $lines = array_values(array_filter(explode("\n", $csv)));
    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toStartWith('time_utc,action,member')
        ->and($lines[1])->toContain('server.tags_updated')
        // The changes cell is JSON, so it starts with "{" and is never read as a formula.
        ->and($csv)->toContain('"{""tags"":""=HYPERLINK');
});

it('keeps formula-looking cells from running in spreadsheets', function () {
    AuditLog::query()->create(['team_id' => $this->team->id, 'action' => '=cmd|calc', 'user_id' => $this->owner->id]);

    $csv = $this->actingAs($this->owner)->get(route('teams.audit-logs.export', $this->team->ulid))->streamedContent();

    expect($csv)->toContain("'=cmd|calc");
});

/* --------------------------------------------------------------- security */

function scanOutput(): string
{
    return implode("\n", [
        'UFW=active', 'UFW_RULE=22/tcp ALLOW Anywhere', 'UFW_RULE=80/tcp ALLOW Anywhere',
        'F2B=installed', 'F2B_JAIL=sshd:3',
        'UPDATES=12;4',
        'SSHD=permitrootlogin prohibit-password', 'SSHD=passwordauthentication no', 'SSHD=port 22',
        'LISTEN=0.0.0.0:22', 'LISTEN=[::]:80', 'LISTEN=*:443', 'LISTEN=127.0.0.1:3306', 'LISTEN=10.0.0.5:6379', 'LISTEN=0.0.0.0:9000',
        'REBOOT=yes',
    ])."\n";
}

it('scores a scan from real findings and ignores checks it could not run', function () {
    [$checks, $details] = SecurityScanner::evaluate(scanOutput());
    $by = collect($checks)->keyBy('key');

    expect($by['firewall']['status'])->toBe('pass')
        ->and($by['ssh_password']['status'])->toBe('pass')
        ->and($by['ssh_root']['status'])->toBe('pass')
        ->and($by['fail2ban']['detail'])->toBe('1 jail(s), 3 address(es) banned now')
        ->and($by['security_updates']['status'])->toBe('fail')
        ->and($by['open_ports']['detail'])->toStartWith('Also listening publicly on: 9000')
        ->and($by['reboot']['status'])->toBe('warn')
        ->and($details['publicPorts'])->toBe([22, 80, 443, 9000])
        // 100 − 10 (security updates) − 2 (ports warn) − 2 (reboot warn)
        ->and(SecurityScanner::score($checks))->toBe(86);

    [$unknown] = SecurityScanner::evaluate('');
    expect(SecurityScanner::score($unknown))->toBeNull();
});

it('runs a scan for operators, stores it and shows it on the security page', function () {
    $this->ssh->respondTo('/sshd -T/', new CommandResult(0, scanOutput(), false));
    $operator = serverMember($this->server, TeamRole::Operator);

    $this->actingAs($operator)->post(route('servers.security-scan', $this->server->ulid))->assertRedirect();

    $scan = ServerSecurityScan::withoutTeamScope()->sole();
    expect($scan->score)->toBe(86)->and($scan->scanned_by)->toBe($operator->id);

    $this->actingAs($this->owner)->get(route('security.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('security/index')
            ->where('servers.0.scan.score', 86)
            ->where('servers.0.canScan', true)
            ->where('team.membersTotal', 2)
            ->has('team.without2fa', 2));

    // Viewers see the page but can't scan, and don't see member names.
    $viewer = serverMember($this->server, TeamRole::Viewer);
    $this->actingAs($viewer)->post(route('servers.security-scan', $this->server->ulid))->assertForbidden();
    $this->actingAs($viewer)->get(route('security.index'))
        ->assertInertia(fn (Assert $page) => $page->where('servers.0.canScan', false)->where('team.without2fa', null));
});

it('records a failed scan when the server cannot be reached and keeps the last 20', function () {
    $this->ssh->failConnections();
    for ($i = 0; $i < 22; $i++) {
        app(SecurityScanner::class)->scan($this->server, $this->owner);
    }

    expect(ServerSecurityScan::withoutTeamScope()->count())->toBe(20)
        ->and(ServerSecurityScan::withoutTeamScope()->latest('id')->first()->status)->toBe('failed');
});
