<?php

declare(strict_types=1);

namespace App\Domains\Notifications;

use App\Domains\Monitoring\Events\ServerCameOnline;
use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Services\Notifier;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\DomainServiceProvider;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\Event;

final class NotificationsServiceProvider extends DomainServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        Event::listen(ServerWentOffline::class, fn (ServerWentOffline $e) => self::server($e->serverId, NotificationEvent::ServerOffline));
        Event::listen(ServerCameOnline::class, fn (ServerCameOnline $e) => self::server($e->serverId, NotificationEvent::ServerOnline));
    }

    private static function server(int $serverId, NotificationEvent $event): void
    {
        $server = Server::withoutTeamScope()->find($serverId);
        $team = $server === null ? null : Team::query()->find($server->team_id);

        if ($server !== null && $team !== null) {
            app(Notifier::class)->send($team, $event, $server);
        }
    }
}
