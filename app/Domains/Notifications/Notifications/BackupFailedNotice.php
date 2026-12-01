<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

final class BackupFailedNotice extends TeamNotification
{
    public function __construct(
        public readonly string $target,
        public readonly string $serverName,
        public readonly string $teamName,
        public readonly ?string $reason,
        public readonly string $url,
    ) {
        parent::__construct();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->error()
            ->subject("Backup failed: {$this->target} on {$this->serverName}")
            ->line("The backup of {$this->target} on {$this->serverName} in {$this->teamName} failed, so no new copy was stored.");

        if ($this->reason !== null) {
            $mail->line($this->reason);
        }

        return $mail->action('View backups', $this->url);
    }
}
