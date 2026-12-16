<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class TwoStepWasReset extends Mailable
{
    public function __construct(
        public string $name,
        public string $resetBy,
        public string $date,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your two-step log-in was reset');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.two-step-reset');
    }
}
