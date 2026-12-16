<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Goes to a new log-in email: the log-in moves there only once this link is opened (#155). */
class ConfirmLoginEmail extends Mailable
{
    public function __construct(
        public string $name,
        public string $url,
        public int $hours,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirm your new Bend BMS log-in email');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.confirm-login-email');
    }
}
