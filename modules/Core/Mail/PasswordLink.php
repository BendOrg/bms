<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A one-time link to choose a password: a new one for someone who forgot it, a first one for someone just invited. */
class PasswordLink extends Mailable
{
    public function __construct(
        public string $name,
        public string $url,
        public int $hours,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Choose a new Bend BMS password');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.password-link');
    }
}
