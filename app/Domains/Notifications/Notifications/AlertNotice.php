<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** A monitoring alert fired or resolved. */
final class AlertNotice extends TeamNotification
{
    public function __construct(
        public readonly string $title,
        public readonly ?string $detail,
        public readonly string $severity,
        public readonly string $teamName,
        public readonly bool $resolved,
        public readonly string $url,
    ) {
        parent::__construct();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(($this->resolved ? 'Resolved: ' : "{$this->severity}: ").$this->title)
            ->line($this->resolved
                ? "This alert in {$this->teamName} has resolved: {$this->title}."
                : "A {$this->severity} alert fired in {$this->teamName}: {$this->title}.");

        if (! $this->resolved) {
            $mail->error();
        }

        if ($this->detail !== null) {
            $mail->line($this->detail);
        }

        return $mail->action('View alerts', $this->url);
    }
}
