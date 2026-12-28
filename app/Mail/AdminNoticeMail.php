<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class AdminNoticeMail extends Mailable
{
    public function __construct(public readonly array $item) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'SakuStok · '.$this->item['title'].' '.$this->item['reference']);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-notice');
    }
}
