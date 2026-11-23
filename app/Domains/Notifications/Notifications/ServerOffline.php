<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

final class ServerOffline extends TeamNotification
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
            ->subject("{$this->serverName} is offline")
            ->line("{$this->serverName} in {$this->teamName} hasn't reported for 3 minutes. Sites on it may be down.")
            ->line("We'll email you when it reports again.")
            ->action('View server', $this->url);
    }
}
