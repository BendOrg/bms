<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The one-time link that lets a new person set a password. */
class Invitation extends Mailable
{
    public function __construct(
        public string $name,
        public string $inviter,
        public string $url,
        public int $hours,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Bend BMS log-in');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.invitation');
    }
}
