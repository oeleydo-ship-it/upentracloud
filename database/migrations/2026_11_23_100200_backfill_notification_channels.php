<?php

declare(strict_types=1);

use App\Domains\Notifications\Enums\NotificationEvent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Members who joined before notifications existed get the same default email notices
 * as new members. Safe to run again: existing channels are left as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('team_members')->orderBy('id')->each(function (object $member) use ($now): void {
            $exists = DB::table('notification_channels')
                ->where('team_id', $member->team_id)->where('type', 'email')->where('user_id', $member->user_id)->exists();

            if ($exists) {
                return;
            }

            $channelId = DB::table('notification_channels')->insertGetId([
                'ulid' => (string) Str::ulid(), 'team_id' => $member->team_id, 'type' => 'email',
                'user_id' => $member->user_id, 'created_at' => $now, 'updated_at' => $now,
            ]);

            DB::table('notification_subscriptions')->insert(array_map(
                fn (NotificationEvent $event) => ['notification_channel_id' => $channelId, 'event' => $event->value],
                NotificationEvent::defaults(),
            ));
        });
    }

    public function down(): void
    {
        // Channels are user settings from here on; nothing to undo.
    }
};
