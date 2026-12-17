<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells a log-in's current address that a system admin asked to move the log-in to another one (#316). */
class LoginEmailChangeAsked extends Mailable
{
    public function __construct(
        public string $name,
        public string $newEmail,
        /** The reason the system admin gave. */
        public string $reason,
        public int $hours,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'A change of your Bend BMS log-in email was asked for');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.login-email-change-asked');
    }
}
