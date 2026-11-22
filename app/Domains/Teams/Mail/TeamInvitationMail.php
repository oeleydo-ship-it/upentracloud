<?php

declare(strict_types=1);

namespace App\Domains\Teams\Mail;

use App\Domains\Teams\Models\TeamInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class TeamInvitationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly TeamInvitation $invitation,
        public readonly string $plainToken,
    ) {
        $this->onQueue('notifications');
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
