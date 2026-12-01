<?php

declare(strict_types=1);

use App\Domains\Monitoring\Buffers\MetricsBuffer;
use App\Domains\Monitoring\Enums\AlertMetric;
use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Enums\AlertStatus;
use App\Domains\Monitoring\Events\ServerCameOnline;
use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Monitoring\Jobs\EvaluateAlertRules;
use App\Domains\Monitoring\Jobs\FlushMetrics;
use App\Domains\Monitoring\Jobs\PruneMetrics;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Monitoring\Models\AlertRule;
use App\Domains\Monitoring\Services\AlertManager;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Notifications\Notifications\AlertNotice;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerMetric;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Notification::fake();
    Date::setTestNow('2026-11-30 12:00:00');
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id, 'name' => 'web-1']);
});

function alertSample(Server $server, string $at, array $values = []): void
{
    ServerMetric::query()->create([
        'server_id' => $server->id, 'recorded_at' => $at, 'cpu_percent' => 10, 'load1' => 0.5,
        'memory_used_mb' => 500, 'memory_total_mb' => 1000, 'disk_used_gb' => 10, 'disk_total_gb' => 100,
        'net_rx_bytes' => 0, 'net_tx_bytes' => 0, ...$values,
    ]);
}

function cpuRule(Server $server, array $attributes = []): AlertRule
{
    return AlertRule::withoutTeamScope()->create([
        'team_id' => $server->team_id, 'server_id' => $server->id, 'metric' => AlertMetric::Cpu,
        'threshold' => 80, 'duration_minutes' => 5, 'severity' => AlertSeverity::Critical, 'enabled' => true, ...$attributes,
    ]);
}

function evaluateAlerts(): void
{
    app()->call([new EvaluateAlertRules, 'handle']);
}

/* ------------------------------------------------------------ ingestion */

it('stores the new agent fields and system facts, and still accepts old agents', function () {
    $secret = str_repeat('s', 40);
    $this->server->forceFill(['agent_token_hash' => hash('sha256', $secret)])->save();
    $token = "{$this->server->ulid}.{$secret}";
    $base = [
        'recorded_at' => now()->toIso8601String(), 'cpu_percent' => 12.5, 'load1' => 0.42, 'memory_used_mb' => 512,
        'memory_total_mb' => 1024, 'disk_used_gb' => 4.2, 'disk_total_gb' => 25, 'net_rx_bytes' => 1000, 'net_tx_bytes' => 2000,
    ];

    $this->withToken($token)->postJson('/api/agent/metrics', [...$base,
        'load5' => 0.5, 'load15' => 0.6, 'swap_used_mb' => 10, 'swap_total_mb' => 2048, 'disk_read_bytes' => 5000,
        'disk_write_bytes' => 9000, 'processes' => 123, 'uptime_seconds' => 3600, 'cpu_cores' => 4,
        'os_name' => 'Ubuntu 24.04.1 LTS', 'kernel' => '6.8.0-45-generic',
        'partitions' => [['mount' => '/', 'total_gb' => 25, 'used_gb' => 4.2], ['mount' => '/data', 'total_gb' => 100, 'used_gb' => 50]],
    ])->assertAccepted();
    $this->withToken($token)->postJson('/api/agent/metrics', $base)->assertAccepted(); // agent v1 payload

    (new FlushMetrics)->handle(app(MetricsBuffer::class));

    [$v2, $v1] = ServerMetric::query()->orderBy('id')->get()->all();
    expect((float) $v2->load15)->toBe(0.6)
        ->and($v2->processes)->toBe(123)
        ->and($v2->disk_write_bytes)->toBe(9000)
        ->and($v1->processes)->toBeNull();

    $server = $this->server->fresh();
    expect($server->os_name)->toBe('Ubuntu 24.04.1 LTS')
        ->and($server->cpu_cores)->toBe(4)
        ->and($server->disk_partitions)->toHaveCount(2)
        ->and($server->disk_partitions[1])->toBe(['mount' => '/data', 'totalGb' => 100, 'usedGb' => 50]);
});

it('rejects malformed partitions', function () {
    $secret = str_repeat('s', 40);
    $this->server->forceFill(['agent_token_hash' => hash('sha256', $secret)])->save();

    $this->withToken("{$this->server->ulid}.{$secret}")->postJson('/api/agent/metrics', [
        'cpu_percent' => 1, 'load1' => 0, 'memory_used_mb' => 1, 'memory_total_mb' => 2, 'disk_used_gb' => 1,
        'disk_total_gb' => 2, 'net_rx_bytes' => 0, 'net_tx_bytes' => 0, 'partitions' => [['mount' => '/']],
    ])->assertUnprocessable();
});

/* ------------------------------------------------------------ evaluation */

it('opens an alert when the average over the window crosses the threshold and notifies once', function () {
    cpuRule($this->server);
    alertSample($this->server, '2026-11-30 11:57:00', ['cpu_percent' => 85]);
    alertSample($this->server, '2026-11-30 11:59:00', ['cpu_percent' => 95]);

    evaluateAlerts();

    $alert = Alert::withoutTeamScope()->sole();
    expect($alert->status)->toBe(AlertStatus::Open)
        ->and($alert->severity)->toBe(AlertSeverity::Critical)
        ->and($alert->title)->toBe('web-1: CPU usage at 90%')
        ->and((float) $alert->value)->toBe(90.0)
        ->and($alert->last_notified_at)->not->toBeNull();
    Notification::assertSentTo($this->owner, AlertNotice::class, fn (AlertNotice $n) => ! $n->resolved);

    // Still breaching: same alert, more occurrences, no second notice.
    evaluateAlerts();
    expect(Alert::withoutTeamScope()->sole()->occurrences)->toBe(2);
    Notification::assertSentToTimes($this->owner, AlertNotice::class, 1);
});

it('does nothing without enough samples, for disabled rules or servers that are not ready', function () {
    cpuRule($this->server);
    alertSample($this->server, '2026-11-30 11:59:00', ['cpu_percent' => 99]);
    alertSample($this->server, '2026-11-30 11:40:00', ['cpu_percent' => 99]); // outside the window
    evaluateAlerts();
    expect(Alert::withoutTeamScope()->count())->toBe(0);

    $other = Server::factory()->ready()->create(['team_id' => $this->server->team_id]);
    cpuRule($other, ['enabled' => false]);
    alertSample($other, '2026-11-30 11:58:00', ['cpu_percent' => 99]);
    alertSample($other, '2026-11-30 11:59:00', ['cpu_percent' => 99]);
    evaluateAlerts();
    expect(Alert::withoutTeamScope()->count())->toBe(0);
});

it('resolves when the metric recovers and reopens silently when it flaps', function () {
    // "Resolved" notices are off by default; this member opts in.
    NotificationChannel::withoutTeamScope()->where('user_id', $this->owner->id)->sole()
        ->subscriptions()->create(['event' => 'alert.resolved']);
    cpuRule($this->server);
    alertSample($this->server, '2026-11-30 11:58:00', ['cpu_percent' => 90]);
    alertSample($this->server, '2026-11-30 11:59:00', ['cpu_percent' => 90]);
    evaluateAlerts();

    Date::setTestNow('2026-11-30 12:10:00');
    alertSample($this->server, '2026-11-30 12:08:00', ['cpu_percent' => 20]);
    alertSample($this->server, '2026-11-30 12:09:00', ['cpu_percent' => 20]);
    evaluateAlerts();

    $alert = Alert::withoutTeamScope()->sole();
    expect($alert->status)->toBe(AlertStatus::Resolved)->and($alert->resolved_by)->toBeNull();
    Notification::assertSentTo($this->owner, AlertNotice::class, fn (AlertNotice $n) => $n->resolved === true);

    Date::setTestNow('2026-11-30 12:20:00');
    alertSample($this->server, '2026-11-30 12:18:00', ['cpu_percent' => 95]);
    alertSample($this->server, '2026-11-30 12:19:00', ['cpu_percent' => 95]);
    evaluateAlerts();

    $alert = Alert::withoutTeamScope()->sole();
    expect($alert->status)->toBe(AlertStatus::Open)->and($alert->occurrences)->toBe(2);
    $fired = Notification::sent($this->owner, AlertNotice::class)->filter(fn (AlertNotice $n) => ! $n->resolved);
    expect($fired)->toHaveCount(1);
});

it('evaluates memory, disk, load and swap from the samples', function () {
    foreach ([[AlertMetric::Memory, 80], [AlertMetric::Disk, 50], [AlertMetric::Load, 2], [AlertMetric::Swap, 50]] as [$metric, $threshold]) {
        cpuRule($this->server, ['metric' => $metric, 'threshold' => $threshold, 'severity' => AlertSeverity::Warning]);
    }
    foreach (['11:58:00', '11:59:00'] as $time) {
        alertSample($this->server, "2026-11-30 {$time}", [
            'memory_used_mb' => 900, 'disk_used_gb' => 60, 'load1' => 3, 'swap_used_mb' => 10, 'swap_total_mb' => 100,
        ]);
    }

    evaluateAlerts();

    expect(Alert::withoutTeamScope()->orderBy('id')->pluck('metric')->map->value->all())->toBe(['memory', 'disk', 'load']);
});

it('opens a silent critical alert when a server goes offline and resolves it when it returns', function () {
    ServerWentOffline::dispatch($this->server->id);

    $alert = Alert::withoutTeamScope()->sole();
    expect($alert->type)->toBe('offline')->and($alert->severity)->toBe(AlertSeverity::Critical);
    Notification::assertNotSentTo($this->owner, AlertNotice::class);

    ServerCameOnline::dispatch($this->server->id);
    expect(Alert::withoutTeamScope()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('prunes resolved alerts after 90 days and keeps open ones', function () {
    ServerWentOffline::dispatch($this->server->id);
    ServerCameOnline::dispatch($this->server->id);
    Date::setTestNow('2027-03-30 12:00:00');
    ServerWentOffline::dispatch($this->server->id);

    (new PruneMetrics)->handle();

    expect(Alert::withoutTeamScope()->sole()->status)->toBe(AlertStatus::Open);
});

/* ------------------------------------------------------------- alert center */

it('lists only the team\'s alerts and lets managers acknowledge and resolve', function () {
    ServerWentOffline::dispatch($this->server->id);
    $alert = Alert::withoutTeamScope()->sole();

    $stranger = User::factory()->withPersonalTeam()->create();
    $theirs = Server::factory()->ready()->create(['team_id' => $stranger->current_team_id]);
    ServerWentOffline::dispatch($theirs->id);

    $this->actingAs($this->owner)->get(route('alerts.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('alerts/index')
            ->has('alerts.data', 1)
            ->where('alerts.data.0.ulid', $alert->ulid)
            ->where('counts.open', 1)
            ->where('canManage', true));

    $this->actingAs($this->owner)->getJson(route('alerts.summary'))->assertOk()
        ->assertJsonPath('open', 1)->assertJsonCount(1, 'items');

    $this->actingAs($stranger)->post(route('alerts.acknowledge', $alert->ulid))->assertNotFound();

    $this->actingAs($this->owner)->post(route('alerts.acknowledge', $alert->ulid))->assertRedirect();
    expect($alert->fresh()->status)->toBe(AlertStatus::Acknowledged)->and($alert->fresh()->acknowledged_by)->toBe($this->owner->id);

    $this->actingAs($this->owner)->post(route('alerts.resolve', $alert->ulid))->assertRedirect();
    expect($alert->fresh()->status)->toBe(AlertStatus::Resolved)->and($alert->fresh()->resolved_by)->toBe($this->owner->id);

    $this->actingAs($this->owner)->get(route('alerts.index', ['status' => 'resolved']))
        ->assertInertia(fn (Assert $page) => $page->has('alerts.data', 1)->where('alerts.data.0.resolvedBy', $this->owner->name));
});

it('lets viewers see alerts but not change them', function () {
    ServerWentOffline::dispatch($this->server->id);
    $viewer = serverMember($this->server, TeamRole::Viewer);

    $this->actingAs($viewer)->get(route('alerts.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('alerts.data', 1));
    $this->actingAs($viewer)->post(route('alerts.acknowledge', Alert::withoutTeamScope()->sole()->ulid))->assertForbidden();
});

/* -------------------------------------------------------- rules and health */

it('lets managers add, disable and delete rules with validation', function () {
    $url = route('servers.alert-rules.store', $this->server->ulid);

    $this->actingAs($this->owner)->post($url, ['metric' => 'cpu', 'threshold' => 150, 'duration_minutes' => 5, 'severity' => 'warning'])
        ->assertSessionHasErrors('threshold');
    $this->actingAs($this->owner)->post($url, ['metric' => 'cpu', 'threshold' => 80, 'duration_minutes' => 0, 'severity' => 'warning'])
        ->assertSessionHasErrors('duration_minutes');
    $this->actingAs($this->owner)->post($url, ['metric' => 'load', 'threshold' => 4, 'duration_minutes' => 10, 'severity' => 'critical'])
        ->assertSessionHasNoErrors();

    $rule = AlertRule::withoutTeamScope()->sole();
    expect($rule->metric)->toBe(AlertMetric::Load)->and($rule->team_id)->toBe($this->server->team_id);

    // An open alert for the rule is resolved when the rule is disabled.
    app(AlertManager::class)->trigger($this->server, $rule->fingerprint(), [
        'type' => 'metric', 'severity' => AlertSeverity::Critical, 'title' => 'load high', 'alert_rule_id' => $rule->id,
    ], notify: false);
    $this->actingAs($this->owner)->put(route('servers.alert-rules.update', [$this->server->ulid, $rule->ulid]), [
        'metric' => 'load', 'threshold' => 4, 'duration_minutes' => 10, 'severity' => 'critical', 'enabled' => false,
    ])->assertSessionHasNoErrors();
    expect($rule->fresh()->enabled)->toBeFalse()
        ->and(Alert::withoutTeamScope()->sole()->status)->toBe(AlertStatus::Resolved);

    $this->actingAs($this->owner)->delete(route('servers.alert-rules.destroy', [$this->server->ulid, $rule->ulid]))->assertRedirect();
    expect(AlertRule::withoutTeamScope()->count())->toBe(0);
});

it('keeps rules to the server and team they belong to', function () {
    $rule = cpuRule($this->server);
    $otherServer = Server::factory()->ready()->create(['team_id' => $this->server->team_id]);
    $viewer = serverMember($this->server, TeamRole::Viewer);

    $this->actingAs($viewer)->post(route('servers.alert-rules.store', $this->server->ulid), [
        'metric' => 'cpu', 'threshold' => 80, 'duration_minutes' => 5, 'severity' => 'warning',
    ])->assertForbidden();
    $this->actingAs($this->owner)->delete(route('servers.alert-rules.destroy', [$otherServer->ulid, $rule->ulid]))->assertNotFound();

    $stranger = User::factory()->withPersonalTeam()->create();
    $this->actingAs($stranger)->getJson(route('servers.health', $this->server->ulid))->assertNotFound();
});

it('serves system facts, disk IO rates, rules and open alerts for the health panel', function () {
    $this->server->forceFill(['os_name' => 'Ubuntu 24.04', 'cpu_cores' => 2, 'disk_partitions' => [['mount' => '/', 'totalGb' => 25, 'usedGb' => 5]]])->save();
    alertSample($this->server, '2026-11-30 11:59:00', ['disk_read_bytes' => 1000, 'disk_write_bytes' => 0, 'load5' => 0.4, 'processes' => 90, 'uptime_seconds' => 100]);
    alertSample($this->server, '2026-11-30 11:59:30', ['disk_read_bytes' => 4000, 'disk_write_bytes' => 600, 'load5' => 0.5, 'processes' => 91, 'uptime_seconds' => 130]);
    cpuRule($this->server);
    ServerWentOffline::dispatch($this->server->id);

    $this->actingAs($this->owner)->getJson(route('servers.health', $this->server->ulid))->assertOk()
        ->assertJsonPath('system.os', 'Ubuntu 24.04')
        ->assertJsonPath('system.cpuCores', 2)
        ->assertJsonPath('system.partitions.0.mount', '/')
        ->assertJsonPath('latest.diskReadBps', 100)
        ->assertJsonPath('latest.diskWriteBps', 20)
        ->assertJsonPath('latest.processes', 91)
        ->assertJsonPath('latest.uptimeSeconds', 130)
        ->assertJsonCount(1, 'rules')
        ->assertJsonCount(1, 'alerts')
        ->assertJsonPath('canManage', true);
});
