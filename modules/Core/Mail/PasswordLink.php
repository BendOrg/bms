<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A new one-time link for someone who already has a password. */
class PasswordLink extends Mailable
{
    public function __construct(
        public string $name,
        public string $url,
        public int $days,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your new Bend BMS password link');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.password-link');
    }
}
