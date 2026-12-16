<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells a person that two-step log-in was set up for their log-in. */
class TwoStepSetUp extends Mailable
{
    public function __construct(
        public string $name,
        public string $date,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Two-step log-in was set up for your BMS log-in');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.two-step-set-up');
    }
}
