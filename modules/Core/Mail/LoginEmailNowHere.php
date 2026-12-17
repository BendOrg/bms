<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells a log-in's new address that a system admin moved the log-in to it (#313). */
class LoginEmailNowHere extends Mailable
{
    public function __construct(
        public string $name,
        /** The reason the system admin gave for the change. */
        public string $reason,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Bend BMS log-in email is now this address');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.login-email-now-here');
    }
}
