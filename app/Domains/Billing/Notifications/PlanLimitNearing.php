<?php

declare(strict_types=1);

namespace App\Domains\Billing\Notifications;

use App\Domains\Notifications\Notifications\TeamNotification;
use Illuminate\Notifications\Messages\MailMessage;

/** A team has used 80% or more of a plan quota (sent at most once per quota a month). */
final class PlanLimitNearing extends TeamNotification
{
    /** @param  string  $summary  "You've used 12 of 15 apps on the Starter plan." */
    public function __construct(
        public readonly string $teamName,
        public readonly string $summary,
        public readonly bool $reached,
        public readonly string $url,
    ) {
        parent::__construct();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->reached ? "{$this->teamName} reached a plan limit" : "{$this->teamName} is nearing a plan limit")
            ->line($this->summary)
            ->line($this->reached
                ? 'Adding more needs a bigger plan. Everything you have keeps working.'
                : 'When you reach the limit, adding more needs a bigger plan. Nothing you have is removed.')
            ->action('See plans', $this->url);
    }
}
