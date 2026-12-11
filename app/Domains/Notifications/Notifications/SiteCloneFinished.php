<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Notifications;

use App\Domains\Applications\Models\Application;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class SiteCloneFinished extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $sourceName,
        public readonly Application $target,
        public readonly bool $succeeded,
        public readonly ?string $failureReason = null,
    ) {
        $this->onQueue('notifications');
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = route('apps.show', $this->target->ulid);
        $serverName = $this->target->server->name;

        if ($this->succeeded) {
            return (new MailMessage)
                ->subject("Site clone completed: {$this->target->name}")
                ->greeting('Your site clone is live')
                ->line("{$this->sourceName} has been cloned to {$this->target->name} on {$serverName} with zero downtime.")
                ->line('All application files and environment configuration have been copied.')
                ->action("Open {$this->target->name}", $url);
        }

        return (new MailMessage)
            ->subject("Site clone failed: {$this->target->name}")
            ->greeting('Site clone did not complete')
            ->line("Cloning {$this->sourceName} to {$this->target->name} on {$serverName} failed.")
            ->when($this->failureReason !== null, fn (MailMessage $mail) => $mail->line("Reason: {$this->failureReason}"))
            ->action("Inspect {$this->target->name}", $url);
    }
}
