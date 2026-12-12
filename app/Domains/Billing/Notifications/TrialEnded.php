<?php

declare(strict_types=1);

namespace App\Domains\Billing\Notifications;

use App\Domains\Notifications\Notifications\TeamNotification;
use Illuminate\Notifications\Messages\MailMessage;

/** A free trial ended without becoming a subscription: the team is on Free now. */
final class TrialEnded extends TeamNotification
{
    public function __construct(
        public readonly string $teamName,
        public readonly string $planName,
        public readonly bool $cancelled,
        public readonly string $url,
    ) {
        parent::__construct();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->teamName}'s {$this->planName} trial has ended")
            ->line($this->cancelled
                ? "The {$this->planName} trial of {$this->teamName} was cancelled, so nothing was charged."
                : "The free trial of {$this->planName} for {$this->teamName} has ended without a card added.")
            ->line("{$this->teamName} is on the Free plan now. Nothing was deleted: servers, apps and other items beyond Free's limits keep working, but adding more needs a paid plan.")
            ->action('Choose a plan', $this->url);
    }
}
