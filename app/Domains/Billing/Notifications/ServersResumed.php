<?php

declare(strict_types=1);

namespace App\Domains\Billing\Notifications;

use App\Domains\Notifications\Notifications\TeamNotification;
use Illuminate\Notifications\Messages\MailMessage;

final class ServersResumed extends TeamNotification
{
    /** @param  list<string>  $servers */
    public function __construct(
        public readonly string $teamName,
        public readonly array $servers,
        public readonly string $url,
    ) {
        parent::__construct();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Payment received: {$this->teamName}'s servers are back on")
            ->line('Thanks, the invoice is paid. These managed servers are starting again: '.implode(', ', $this->servers).'.')
            ->action('View servers', $this->url);
    }
}
