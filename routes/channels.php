<?php

use App\Domains\Deployments\Channels\ApplicationChannel;
use App\Domains\Servers\Channels\ServerChannel;
use App\Domains\Servers\Models\TerminalSession;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

Broadcast::channel('servers.{ulid}', ServerChannel::class);
Broadcast::channel('apps.{ulid}', ApplicationChannel::class);

// A terminal's output goes only to the member who opened it.
Broadcast::channel('terminal.{ulid}', fn ($user, string $ulid) => TerminalSession::withoutTeamScope()
    ->where('ulid', $ulid)->where('user_id', $user->id)->exists());
