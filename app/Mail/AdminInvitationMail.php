<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class AdminInvitationMail extends Mailable
{
    public function __construct(public readonly string $code, public readonly string $deadline) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Undangan menjadi admin SakuStok');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-invitation', with: [
            'address' => rtrim(config('app.url'), '/').route('invitation.show', absolute: false),
        ]);
    }
}
