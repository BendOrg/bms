<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells the owner of a log-in that a password was set for it from a one-time link (#161). */
class PasswordWasSet extends Mailable
{
    public function __construct(
        public string $name,
        public string $date,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'The password of your Bend BMS log-in was set');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.password-set');
    }
}
