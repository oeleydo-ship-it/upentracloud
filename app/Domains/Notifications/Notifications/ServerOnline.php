<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

final class ServerOnline extends TeamNotification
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
            ->subject("{$this->serverName} is back online")
            ->line("{$this->serverName} in {$this->teamName} is reporting again.")
            ->action('View server', $this->url);
    }
}
