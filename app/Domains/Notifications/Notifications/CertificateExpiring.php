<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

final class CertificateExpiring extends TeamNotification
{
    public function __construct(
        public readonly string $hostname,
        public readonly string $appName,
        public readonly string $teamName,
        public readonly int $days,
        public readonly string $url,
    ) {
        parent::__construct();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $when = $this->days === 1 ? 'in 1 day' : "in {$this->days} days";

        return (new MailMessage)
            ->subject("The certificate for {$this->hostname} expires {$when}")
            ->line("The HTTPS certificate for {$this->hostname} ({$this->appName} in {$this->teamName}) expires {$when} and hasn't renewed yet.")
            ->line("Check that the domain still points at the server, then reissue it from the app's Domains tab.")
            ->action('View app', $this->url);
    }
}
