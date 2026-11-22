<?php

use App\Domains\Deployments\Channels\ApplicationChannel;
use App\Domains\Servers\Channels\ServerChannel;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

Broadcast::channel('servers.{ulid}', ServerChannel::class);
Broadcast::channel('apps.{ulid}', ApplicationChannel::class);
