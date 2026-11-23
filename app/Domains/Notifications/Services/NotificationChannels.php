<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Services;

use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Teams\Models\Team;
use App\Models\User;

/** Each team member has one email channel per team, created with the default-on events. */
final class NotificationChannels
{
    public function ensureDefaults(Team $team, User $user): NotificationChannel
    {
        $channel = NotificationChannel::withoutTeamScope()->firstOrCreate(
            ['team_id' => $team->id, 'type' => 'email', 'user_id' => $user->id],
        );

        if ($channel->wasRecentlyCreated) {
            $channel->subscriptions()->createMany(array_map(fn (NotificationEvent $e) => ['event' => $e], NotificationEvent::defaults()));
        }

        return $channel;
    }

    /** @param  list<NotificationEvent>  $events */
    public function update(Team $team, User $user, array $events): void
    {
        $channel = NotificationChannel::withoutTeamScope()->firstOrCreate(
            ['team_id' => $team->id, 'type' => 'email', 'user_id' => $user->id],
        );

        $channel->subscriptions()->delete();
        $channel->subscriptions()->createMany(array_map(fn (NotificationEvent $e) => ['event' => $e], array_values(array_unique($events, SORT_REGULAR))));
    }

    public function remove(Team $team, User $user): void
    {
        NotificationChannel::withoutTeamScope()->where('team_id', $team->id)->where('user_id', $user->id)->delete();
    }

    /** @return list<string> */
    public function eventsFor(Team $team, User $user): array
    {
        $channel = NotificationChannel::withoutTeamScope()->where('team_id', $team->id)->where('user_id', $user->id)->first();

        return $channel === null ? [] : self::values($channel);
    }

    /** @return list<string> event values in the enum's order */
    public static function values(NotificationChannel $channel): array
    {
        $subscribed = $channel->subscriptions->map(fn ($s) => $s->event)->all();

        return array_values(array_map(
            fn (NotificationEvent $e) => $e->value,
            array_filter(NotificationEvent::cases(), fn (NotificationEvent $e) => in_array($e, $subscribed, true)),
        ));
    }
}
