<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** To the address a person last confirmed, when a system admin gave their log-in back at another one (#344). */
class LoginReinstatedElsewhere extends Mailable
{
    public function __construct(
        public string $name,
        public string $newEmail,
        public string $by,
        public string $date,
        public string $reason,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Bend BMS log-in was given at a new email');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.login-reinstated-elsewhere');
    }
}
