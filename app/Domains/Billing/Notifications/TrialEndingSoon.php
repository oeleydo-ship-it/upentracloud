<?php

declare(strict_types=1);

namespace App\Domains\Billing\Notifications;

use App\Domains\Notifications\Notifications\TeamNotification;
use Illuminate\Notifications\Messages\MailMessage;

/** A free trial ends in a few days: with a card on file it's charged, without one it ends. */
final class TrialEndingSoon extends TeamNotification
{
    public function __construct(
        public readonly string $teamName,
        public readonly string $planName,
        public readonly string $endsOn,
        public readonly bool $cardOnFile,
        public readonly string $url,
    ) {
        parent::__construct();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject("{$this->teamName}'s {$this->planName} trial ends on {$this->endsOn}");

        return $this->cardOnFile
            ? $mail->line("The free trial of {$this->planName} for {$this->teamName} ends on {$this->endsOn}.")
                ->line('Your card will be charged then and the plan carries on. To stop that, cancel before the trial ends.')
                ->action('Manage billing', $this->url)
            : $mail->line("The free trial of {$this->planName} for {$this->teamName} ends on {$this->endsOn}.")
                ->line("Add a card to stay on {$this->planName}. Nothing is charged before the trial ends.")
                ->line("Without one, the team moves to the Free plan. Nothing is deleted: servers and apps beyond Free's limits keep running, but you can't add more until you upgrade.")
                ->action('Add a card', $this->url);
    }
}
