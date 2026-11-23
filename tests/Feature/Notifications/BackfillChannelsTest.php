<?php

declare(strict_types=1);

use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;

it('gives every existing team member the default email notices, once', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $team = Team::query()->findOrFail($owner->current_team_id);
    $dev = User::factory()->create();
    $team->members()->attach($dev, ['role' => TeamRole::Developer->value]);
    NotificationChannel::withoutTeamScope()->delete(); // as before phase 4

    $migration = require database_path('migrations/2026_11_23_100200_backfill_notification_channels.php');
    $migration->up();
    $migration->up();

    $channels = NotificationChannel::withoutTeamScope()->with('subscriptions')->where('team_id', $team->id)->orderBy('user_id')->get();
    expect($channels->pluck('user_id')->all())->toBe([$owner->id, $dev->id])
        ->and($channels->first()->subscriptions->pluck('event')->map->value->sort()->values()->all())
        ->toBe(collect(NotificationEvent::defaults())->map->value->sort()->values()->all());
});
