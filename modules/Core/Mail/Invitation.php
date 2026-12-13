<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells a new person they have a log-in and to choose a password through Forgot your password? on the log-in page. */
class Invitation extends Mailable
{
    public function __construct(
        public string $name,
        public string $inviter,
        public string $loginUrl,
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
