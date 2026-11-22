<?php

declare(strict_types=1);

namespace App\Domains\Teams\Mail;

use App\Domains\Teams\Models\TeamInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\SerializesModels;

final class TeamInvitationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** A cancelled invitation drops the queued mail instead of failing (and parking the token in failed jobs). */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly TeamInvitation $invitation,
        public readonly string $plainToken,
    ) {
        $this->onQueue('notifications');
        $this->afterCommit();
    }

    /**
     * Skip sending when the invitation was re-issued after this mail was queued:
     * its token no longer matches, so the link would be dead.
     */
    public function send($mailer): ?SentMessage
    {
        if (! $this->invitation->matchesToken($this->plainToken)) {
            return null;
        }

        /** @var MailFactory|Mailer $mailer */
        return parent::send($mailer);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "You're invited to join {$this->invitation->team->name} on Upentra");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.team-invitation', with: [
            'teamName' => $this->invitation->team->name,
            'role' => $this->invitation->role->label(),
            'expiresAt' => $this->invitation->expires_at->toFormattedDayDateString(),
            'acceptUrl' => route('invitations.show', ['invitation' => $this->invitation->ulid, 'token' => $this->plainToken]),
        ]);
    }
}
