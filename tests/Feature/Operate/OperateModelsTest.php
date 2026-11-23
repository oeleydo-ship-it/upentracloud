<?php

declare(strict_types=1);

use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Monitoring\Models\ServerMetricRollup;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Notifications\Models\NotificationSubscription;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('encrypts database user passwords and never serialises them', function () {
    $user = DatabaseUser::factory()->create(['password' => 'pw-plain-secret']);

    expect(DB::table('database_users')->value('password'))->not->toContain('pw-plain-secret')
        ->and($user->fresh()->password)->toBe('pw-plain-secret')
        ->and(json_encode($user->toArray()))->not->toContain('pw-plain-secret');
});

it('keeps database and user names unique per server and engine', function () {
    $db = DatabaseInstance::factory()->create(['name' => 'shop']);
    DatabaseInstance::factory()->create(['server_id' => $db->server_id, 'team_id' => $db->team_id, 'name' => 'shop', 'engine' => DatabaseEngine::PostgreSql]);

    expect(fn () => DatabaseInstance::factory()->create(['server_id' => $db->server_id, 'team_id' => $db->team_id, 'name' => 'shop']))
        ->toThrow(UniqueConstraintViolationException::class);

    $user = DatabaseUser::factory()->create(['username' => 'shop']);
    expect(fn () => DatabaseUser::factory()->create(['server_id' => $user->server_id, 'team_id' => $user->team_id, 'username' => 'shop']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('links users to the databases they can use', function () {
    $db = DatabaseInstance::factory()->create();
    $user = DatabaseUser::factory()->create(['server_id' => $db->server_id, 'team_id' => $db->team_id]);

    $user->databases()->attach($db);
    app(CurrentTeam::class)->set($db->team);

    expect($user->databases()->pluck('name')->all())->toBe([$db->name])
        ->and($db->users()->pluck('username')->all())->toBe([$user->username]);
});

it('hides other teams databases, users, cron jobs and workers', function () {
    DatabaseInstance::factory()->create();
    DatabaseUser::factory()->create();
    CronJob::factory()->create();
    Worker::factory()->create();
    $alice = User::factory()->withPersonalTeam()->create();
    app(CurrentTeam::class)->set($alice->currentTeam);

    expect(DatabaseInstance::query()->count())->toBe(0)
        ->and(DatabaseUser::query()->count())->toBe(0)
        ->and(CronJob::query()->count())->toBe(0)
        ->and(Worker::query()->count())->toBe(0)
        ->and(NotificationChannel::query()->pluck('user_id')->all())->toBe([$alice->id]);
});

it('gives tenant rows a public ulid', function () {
    expect(DatabaseInstance::factory()->create()->getRouteKeyName())->toBe('ulid')
        ->and(CronJob::factory()->create()->ulid)->toHaveLength(26)
        ->and(Worker::factory()->create()->processes)->toBe(1);
});

it('lists the spec engines and notification events', function () {
    expect(array_column(DatabaseEngine::cases(), 'value'))->toBe(['mysql', 'postgresql'])
        ->and(array_column(NotificationEvent::cases(), 'value'))->toBe([
            'deployment.failed', 'deployment.completed', 'server.offline', 'server.online', 'certificate.expiring', 'server.suspended',
        ])
        ->and(array_map(fn (NotificationEvent $e) => $e->value, NotificationEvent::defaults()))->toBe([
            'deployment.failed', 'server.offline', 'server.online', 'certificate.expiring', 'server.suspended',
        ]);
});

it('keeps one rollup per server, resolution and bucket', function () {
    $server = Server::factory()->create();
    $row = ['server_id' => $server->id, 'resolution' => '5m', 'bucket_at' => '2026-11-22 10:00:00', 'cpu_avg' => 10, 'cpu_max' => 20,
        'memory_used_avg_mb' => 100, 'memory_total_mb' => 1000, 'disk_used_gb' => 1, 'disk_total_gb' => 10, 'net_rx_bps' => 0, 'net_tx_bps' => 0];
    ServerMetricRollup::query()->create($row);

    expect(fn () => ServerMetricRollup::query()->create($row))->toThrow(UniqueConstraintViolationException::class);
});

it('subscribes a team member channel to events once', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $member = User::factory()->create();
    $channel = NotificationChannel::query()->create(['team_id' => $owner->current_team_id, 'type' => 'email', 'user_id' => $member->id]);
    $channel->subscriptions()->create(['event' => NotificationEvent::DeploymentFailed]);

    expect($channel->fresh()->subscriptions->first()?->event)->toBe(NotificationEvent::DeploymentFailed)
        ->and(fn () => NotificationSubscription::query()->create(['notification_channel_id' => $channel->id, 'event' => 'deployment.failed']))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => NotificationChannel::query()->create(['team_id' => $owner->current_team_id, 'type' => 'email', 'user_id' => $member->id]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('adds heartbeat, postgres and service columns to servers and an expiry marker to domains', function () {
    $server = Server::factory()->create();
    $server->forceFill(['unreachable_since' => now(), 'postgres_installed_at' => now(), 'service_status' => ['nginx' => 'active']])->save();

    $fresh = $server->fresh();
    expect($fresh->unreachable_since)->not->toBeNull()
        ->and($fresh->postgres_installed_at)->not->toBeNull()
        ->and($fresh->service_status)->toBe(['nginx' => 'active'])
        ->and(DB::getSchemaBuilder()->hasColumn('domains', 'expiry_notified_at'))->toBeTrue();
});
