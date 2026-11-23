<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** Sent by billing (phase 5) when a server is suspended. */
final class ServerSuspended extends TeamNotification
{
    public function __construct(
        public readonly string $serverName,
        public readonly string $teamName,
        public readonly string $url,
    ) {
        parent::__construct();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->error()
            ->subject("{$this->serverName} was suspended")
            ->line("{$this->serverName} in {$this->teamName} was suspended and its sites are offline.")
            ->action('View server', $this->url);
    }
}
