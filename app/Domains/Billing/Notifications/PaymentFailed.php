<?php

declare(strict_types=1);

namespace App\Domains\Billing\Notifications;

use App\Domains\Notifications\Notifications\TeamNotification;
use Illuminate\Notifications\Messages\MailMessage;

final class PaymentFailed extends TeamNotification
{
    public function __construct(
        public readonly string $teamName,
        public readonly int $graceDays,
        public readonly string $url,
    ) {
        parent::__construct();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->error()
            ->subject("Payment for {$this->teamName} failed")
            ->line("We couldn't collect the latest invoice for {$this->teamName}.")
            ->line("Update the card within {$this->graceDays} days to keep managed servers running. After that they're powered off.")
            ->action('Update card', $this->url);
    }
}
