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
            ->line("A subscription of {$this->teamName} ended, but managed servers it paid for are still running and can't be billed.")
            ->line("Renew it in Billing within {$this->graceDays} days to keep them. After that they're powered off, and later deleted.")
            ->action('Open Billing', $this->url);
    }
}
