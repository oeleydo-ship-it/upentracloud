<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To super admins: marketplace templates that failed last night's smoke test. */
final class TemplateSmokeTestsFailed extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  list<string>  $failures  "Ghost: The deploy failed." */
    public function __construct(public readonly array $failures, public readonly string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $count = count($this->failures);
        $mail = (new MailMessage)
            ->error()
            ->subject($count === 1 ? '1 marketplace template failed its smoke test' : "{$count} marketplace templates failed their smoke test")
            ->line('These templates didn\'t install and answer on their sign-in page last night:');

        foreach ($this->failures as $failure) {
            $mail->line($failure);
        }

        return $mail->action('View templates', $this->url);
    }
}
