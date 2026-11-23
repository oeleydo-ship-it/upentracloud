<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

final class DeploymentFinished extends TeamNotification
{
    public function __construct(
        public readonly string $appName,
        public readonly string $teamName,
        public readonly bool $failed,
        public readonly ?string $reason,
        public readonly string $url,
    ) {
        parent::__construct();
    }

    public function toMail(object $notifiable): MailMessage
    {
        if (! $this->failed) {
            return (new MailMessage)
                ->subject("{$this->appName} deployed")
                ->line("A new version of {$this->appName} in {$this->teamName} is live.")
                ->action('View deployment', $this->url);
        }

        return (new MailMessage)
            ->error()
            ->subject("Deploy of {$this->appName} failed")
            ->line("A deploy of {$this->appName} in {$this->teamName} failed. The previous version is still running.")
            ->line('Reason: '.($this->reason ?? 'Unknown.'))
            ->action('View deployment', $this->url);
    }
}
