<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells the old address that the log-in email was changed. */
class LoginEmailChanged extends Mailable
{
    public function __construct(
        public string $name,
        public string $newEmail,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Bend BMS log-in email was changed');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.login-email-changed');
    }
}
