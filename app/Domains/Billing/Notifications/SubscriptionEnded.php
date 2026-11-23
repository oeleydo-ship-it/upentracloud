<?php

declare(strict_types=1);

namespace App\Domains\Billing\Notifications;

use App\Domains\Notifications\Notifications\TeamNotification;
use Illuminate\Notifications\Messages\MailMessage;

final class SubscriptionEnded extends TeamNotification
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
            ->subject("{$this->teamName} has managed servers but no subscription")
            ->line("{$this->teamName}'s subscription ended, but its managed servers are still running and can't be billed.")
            ->line("Choose a plan within {$this->graceDays} days to keep them. After that they're powered off, and later deleted.")
            ->action('Choose a plan', $this->url);
    }
}
