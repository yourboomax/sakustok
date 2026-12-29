<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class AdminInvitationPendingMail extends Mailable
{
    public function __construct(public readonly string $deadline) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Undangan admin SakuStok sedang menunggu persetujuan');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-invitation-pending');
    }
}
