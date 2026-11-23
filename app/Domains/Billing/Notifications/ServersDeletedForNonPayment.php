<?php

declare(strict_types=1);

namespace App\Domains\Billing\Notifications;

use App\Domains\Notifications\Notifications\TeamNotification;
use Illuminate\Notifications\Messages\MailMessage;

final class ServersDeletedForNonPayment extends TeamNotification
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
            ->error()
            ->subject("Managed servers of {$this->teamName} were deleted")
            ->line("The invoice for {$this->teamName} stayed unpaid, so these managed servers and the apps on them were deleted: ".implode(', ', $this->servers).'.')
            ->action('Open billing', $this->url);
    }
}
